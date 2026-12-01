<?php

namespace App\Services;

use App\Models\QualityFormDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;
use ZipArchive;

class QualityFormImport
{
    public function __construct(private QualityFormStorage $storage) {}

    public const MAX_UPLOAD_KIB = 102400;

    public const MAX_SELECTED_FILES = 100;

    public const MAX_FILES_PER_REQUEST = 20;

    private const DOCUMENT_EXTENSIONS = ['doc', 'docx', 'pdf'];

    private const MAX_ENTRIES = 2000;

    private const MAX_DOCUMENT_BYTES = 24 * 1024 * 1024;

    private const MAX_BATCH_BYTES = 256 * 1024 * 1024;

    private const DRIVE_FILE_TIMEOUT_SECONDS = 480;

    public function importFile(UploadedFile $file, int $userId, string $officeCode, ?string $batchId = null): string
    {
        $size = $file->getSize();
        if ($size === false || $size > self::MAX_DOCUMENT_BYTES) {
            return 'skipped';
        }

        return $this->importDocument(
            $file->getPathname(),
            $file->getClientOriginalName(),
            null,
            $size,
            $userId,
            $officeCode,
            $batchId
        );
    }

    public function import(UploadedFile $file, int $userId, string $officeCode, ?callable $progress = null, ?string $batchId = null): array
    {
        $archive = new ZipArchive();
        if ($archive->open($file->getPathname(), ZipArchive::RDONLY) !== true) {
            throw ValidationException::withMessages(['files' => 'Upload a readable ZIP archive.']);
        }

        $summary = ['imported' => 0, 'duplicates' => 0, 'skipped' => 0, 'failed' => 0];
        try {
            $this->checkBatchSize($archive);
            if ($progress !== null) {
                $total = 0;
                for ($index = 0; $index < $archive->numFiles; $index++) {
                    $total += (int) ! str_ends_with($archive->getNameIndex($index), '/');
                }
                $progress(['type' => 'total', 'total' => $total]);
            }
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $entry = $archive->statIndex($index);
                if (str_ends_with($entry['name'], '/')) {
                    continue;
                }

                $progress && $progress(['type' => 'file', 'id' => $index, 'name' => $entry['name'], 'status' => 'uploading']);
                try {
                    $result = $this->importEntry($archive, $index, $entry, $userId, $officeCode, $batchId);
                } catch (Throwable $exception) {
                    report($exception);
                    $result = 'failed';
                }

                $summary[$result]++;
                $progress && $progress(['type' => 'file', 'id' => $index, 'name' => $entry['name'], 'status' => $result]);
            }
        } finally {
            $archive->close();
        }

        return $summary;
    }

    private function checkBatchSize(ZipArchive $archive): void
    {
        if ($archive->numFiles > self::MAX_ENTRIES) {
            throw ValidationException::withMessages(['files' => 'Split the archive into batches of up to 2,000 entries.']);
        }

        $expandedSize = 0;
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $entry = $archive->statIndex($index);
            if ($entry === false || ($expandedSize += $entry['size']) > self::MAX_BATCH_BYTES) {
                throw ValidationException::withMessages(['files' => 'The ZIP could not be read or would expand beyond 256 MB. Split the files into smaller batches.']);
            }
        }
    }

    private function importEntry(ZipArchive $archive, int $index, array $entry, int $userId, string $officeCode, ?string $batchId): string
    {
        $relativePath = str_replace('\\', '/', $entry['name']);
        $filename = basename($relativePath);
        $folder = dirname($relativePath);
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if (! in_array($extension, self::DOCUMENT_EXTENSIONS, true) || str_starts_with($filename, '~$')
            || ! mb_check_encoding($relativePath, 'UTF-8')
            || preg_match('~(^/|(^|/)\.\.?(/|$)|[:\x00-\x1f\x7f])~', $relativePath)
            || mb_strlen($filename) > 255 || mb_strlen($folder) > 1024
            || $entry['size'] > self::MAX_DOCUMENT_BYTES) {
            return 'skipped';
        }

        $input = $archive->getStreamIndex($index);
        if ($input === false) {
            return 'skipped';
        }

        $temporary = tmpfile();
        try {
            if ($temporary === false) {
                throw new RuntimeException('Unable to create a temporary file for Quality Forms.');
            }

            $size = stream_copy_to_stream($input, $temporary, self::MAX_DOCUMENT_BYTES + 1);
            $localPath = stream_get_meta_data($temporary)['uri'];
            if ($size === false || $size !== $entry['size']) {
                return 'skipped';
            }

            return $this->importDocument($localPath, $filename, $folder === '.' ? null : $folder, $size, $userId, $officeCode, $batchId);
        } finally {
            fclose($input);
            if (is_resource($temporary)) {
                fclose($temporary);
            }
        }
    }

    private function importDocument(string $localPath, string $filename, ?string $folder, int $size, int $userId, string $officeCode, ?string $batchId): string
    {
        if ($this->storage->usesDrive() && (int) ini_get('max_execution_time') > 0) {
            // PHP on Windows counts remote transfer time toward the request timeout.
            set_time_limit(max((int) ini_get('max_execution_time'), self::DRIVE_FILE_TIMEOUT_SECONDS));
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (! in_array($extension, self::DOCUMENT_EXTENSIONS, true) || str_starts_with($filename, '~$')
            || ! mb_check_encoding($filename, 'UTF-8') || mb_strlen($filename) > 255
            || preg_match('~[:\x00-\x1f\x7f]~', $filename)
            || ! $this->isSupportedDocument($localPath, $extension)) {
            return 'skipped';
        }

        $hash = hash_file('sha256', $localPath);
        if ($hash === false) {
            throw new RuntimeException('Unable to hash the Quality Form document.');
        }
        if (QualityFormDocument::where('sha256', $hash)->exists()) {
            return 'duplicates';
        }

        $stream = fopen($localPath, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Unable to read the Quality Form document.');
        }

        try {
            $result = $this->storeDocument($stream, [
                'filename' => $filename,
                'source_folder' => $folder,
                'sha256' => $hash,
                'size' => $size,
                'imported_by' => $userId,
                'office_code' => $officeCode,
                'import_batch_id' => $batchId,
            ]);
            return $result;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function isSupportedDocument(string $path, string $extension): bool
    {
        if ($extension === 'pdf') {
            return (new \finfo(FILEINFO_MIME_TYPE))->file($path) === 'application/pdf';
        }

        if ($extension === 'doc') {
            return (new \finfo(FILEINFO_MIME_TYPE))->file($path) === 'application/msword';
        }

        $document = new ZipArchive();
        if ($document->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }

        try {
            $contentTypes = $document->getFromName('[Content_Types].xml', 65536);

            return is_string($contentTypes)
                && str_contains($contentTypes, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml')
                && $document->locateName('word/document.xml') !== false
                && $document->locateName('word/vbaProject.bin', ZipArchive::FL_NOCASE) === false;
        } finally {
            $document->close();
        }
    }

    private function storeDocument($stream, array $attributes): string
    {
        if (! $this->storage->usesDrive()) {
            throw new RuntimeException('Google Drive is not configured. No local copy was saved.');
        }

        return $this->storeInDrive($stream, $attributes);
    }

    private function storeInDrive($stream, array $attributes): string
    {
        $location = $this->storage->upload($stream, $attributes['filename'], (string) $attributes['office_code']);
        try {
            $result = DB::transaction(function () use ($attributes, $location) {
                $document = QualityFormDocument::withTrashed()->createOrFirst(
                    ['sha256' => $attributes['sha256']], [...$attributes, 'storage_path' => $location]
                );
                if (! $document->wasRecentlyCreated) {
                    $document = QualityFormDocument::withTrashed()->lockForUpdate()->findOrFail($document->id);
                    if (! $document->trashed()) {
                        return 'duplicates';
                    }
                    $document->fill([...$attributes, 'storage_path' => $location]);
                    $document->restore();
                }
                $this->storage->syncCatalog($document);

                return 'imported';
            });
        } catch (Throwable $exception) {
            $this->storage->discard($location);
            throw $exception;
        }
        if ($result === 'duplicates') {
            $this->storage->discard($location);
        }

        return $result;
    }
}
