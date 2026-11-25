<?php

namespace App\Services;

use App\Models\QualityFormDocument;
use App\Models\QualityFormTemplate;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class QualityFormPdfPreview
{
    public function prepareDocuments(iterable $documents, QualityFormBranding $branding): array
    {
        $sources = [];
        $paths = [];
        $ready = [];
        foreach ($documents as $document) {
            $extension = strtolower(pathinfo($document->filename, PATHINFO_EXTENSION));
            try {
                if ($document->usesDrivePdfPreview()) {
                    if ($extension === 'pdf' || $this->prepareDrivePreview($document, $branding, $extension)) {
                        $ready[$document->id] = true;
                    }
                    continue;
                }
                if ($this->cachedDrivePreview($document, $extension) !== null) {
                    $ready[$document->id] = true;
                    continue;
                }
                if ($extension === 'pdf' && is_file($document->localPath())) {
                    $this->cacheDrivePdf($document, $document->localPath());
                    $ready[$document->id] = true;
                    continue;
                }
                if (! in_array($extension, ['doc', 'docx'], true)) {
                    continue;
                }
                $path = $branding->effectivePath($document);
                if (! is_file($path)) {
                    continue;
                }
                $sources[$path] = $extension;
                $paths[$document->id] = $path;
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $previews = $this->convertBatch($sources);
        foreach ($paths as $id => $path) {
            if (isset($previews[$path])) {
                $ready[$id] = true;
            }
        }

        return $ready;
    }

    private function drivePreviewKey(QualityFormDocument $document): string
    {
        $settings = QualityFormTemplate::effectiveSettings(
            QualityFormTemplate::current(), QualityFormTemplate::current($document->id), $document->id
        );

        return hash('sha256', json_encode([$document->currentStoragePath(), $settings], JSON_THROW_ON_ERROR));
    }

    private function catalogPreview(QualityFormDocument $document)
    {
        return \Illuminate\Support\Facades\DB::connection('qams_warehouse')
            ->table('quality_form_document_catalog')->where('document_id', $document->id)->whereNull('deleted_at');
    }

    public function drivePreviewId(QualityFormDocument $document): ?string
    {
        if (strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) === 'pdf') {
            return app(QualityFormStorage::class)->driveId($document->currentStoragePath());
        }

        return $this->catalogPreview($document)->where('preview_source_key', $this->drivePreviewKey($document))
            ->value('preview_drive_file_id');
    }

    private function prepareDrivePreview(QualityFormDocument $document, QualityFormBranding $branding, string $extension): bool
    {
        return \Illuminate\Support\Facades\Cache::lock('qf-drive-pdf:'.$document->id, 300)->get(function () use ($document, $branding, $extension) {
            $key = $this->drivePreviewKey($document);
            $entry = $this->catalogPreview($document)->first();
            if ($entry?->preview_source_key === $key && $entry->preview_drive_file_id) {
                return true;
            }
            if ($entry === null) {
                return false;
            }
            $storage = app(QualityFormStorage::class);
            $path = $this->cachedDrivePreview($document, $extension);
            $temporary = $path === null;
            $path ??= $this->convertDraft($branding->effectivePath($document), $extension);
            if ($path === null) {
                return false;
            }
            $stream = fopen($path, 'rb');
            try {
                $location = $storage->upload($stream, 'Preview - '.pathinfo($document->filename, PATHINFO_FILENAME).'.pdf', $document->office_code);
            } finally {
                fclose($stream);
                if ($temporary) {
                    unlink($path);
                }
            }
            try {
                $published = $this->catalogPreview($document)
                    ->where('current_drive_file_id', $entry->current_drive_file_id)
                    ->update(['preview_drive_file_id' => $storage->driveId($location), 'preview_source_key' => $key]);
            } catch (\Throwable $exception) {
                $storage->discard($location);
                throw $exception;
            }
            if (! $published) {
                $storage->discard($location);
                return false;
            }
            if ($entry->preview_drive_file_id) {
                try {
                    $storage->discard('drive:'.$entry->preview_drive_file_id);
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }

            return true;
        }) === true;
    }

    public function cachedDrivePreview(QualityFormDocument $document, string $extension): ?string
    {
        if (! str_starts_with($document->storage_path, 'drive:') || $document->latestFileRevision !== null) {
            return null;
        }
        if ($extension === 'docx' && QualityFormTemplate::effectiveSettings(
            QualityFormTemplate::current(), QualityFormTemplate::current($document->id), $document->id
        ) !== null) {
            return null;
        }
        $path = $this->previewPath($document->sha256, $extension);

        return is_file($path) ? $path : null;
    }

    public function cacheDrivePdf(QualityFormDocument $document, string $source): string
    {
        if (! str_starts_with($document->storage_path, 'drive:')) {
            return $source;
        }
        $target = $this->previewPath($document->sha256, 'pdf');
        File::ensureDirectoryExists(dirname($target), 0700);
        $this->publish($source, $target);

        return is_file($target) ? $target : $source;
    }

    private function cachePath(string $source, string $extension): ?string
    {
        $hash = is_file($source) ? hash_file('sha256', $source) : false;
        if ($hash === false) {
            return null;
        }

        return $this->previewPath($hash, $extension);
    }

    private function previewPath(string $hash, string $extension): string
    {
        return storage_path('app/private/quality-forms/previews/'.$extension.'-'.$hash.'.pdf');
    }

    public function convert(string $source, string $extension = 'docx'): ?string
    {
        $sources = [$source => $extension];
        $started = hrtime(true);
        $preview = $this->convertBatch($sources)[$source] ?? null;

        $binary = config('quality_forms.office_binary');
        // Give a quick renderer startup failure one fresh profile without doubling the timeout.
        if ($preview === null && hrtime(true) - $started < 10_000_000_000
            && is_file($source) && is_string($binary) && is_file($binary)) {
            $preview = $this->convertBatch($sources)[$source] ?? null;
        }

        return $preview;
    }

    public function convertDraft(string $source, string $extension = 'docx'): ?string
    {
        $output = tempnam(sys_get_temp_dir(), 'qams-draft-');
        if ($output === false) {
            return null;
        }

        if (isset($this->convertBatch([$source => $extension], $output)[$source])) {
            return $output;
        }

        unlink($output);

        return null;
    }

    /** @param array<string, string> $sources Absolute source paths mapped to their Word extensions. */
    public function convertBatch(array $sources, ?string $draftOutput = null): array
    {
        $directory = storage_path('app/private/quality-forms/previews');
        $pending = [];
        $results = [];
        foreach ($sources as $source => $extension) {
            $extension = $extension === 'doc' ? 'doc' : 'docx';
            $cached = $this->cachePath($source, $extension);
            if ($cached === null) {
                continue;
            }
            if ($draftOutput === null && is_file($cached)) {
                $results[$source] = $cached;
            } else {
                $pending[$source] = ['extension' => $extension, 'cached' => $cached];
            }
        }

        $binary = config('quality_forms.office_binary');
        if (! $pending || ! is_string($binary) || ! is_file($binary)) {
            return $results;
        }

        $workspace = sys_get_temp_dir().DIRECTORY_SEPARATOR.'qams-word-'.Str::uuid();
        try {
            if ($draftOutput === null) {
                File::ensureDirectoryExists($directory, 0700);
            }
            File::makeDirectory($workspace, 0700);
            $inputs = [];
            foreach ($pending as $source => $document) {
                $basename = 'form-'.count($inputs);
                $input = $workspace.DIRECTORY_SEPARATOR.$basename.'.'.$document['extension'];
                if (@copy($source, $input)) {
                    $inputs[$source] = $input;
                    $pending[$source]['output'] = $workspace.DIRECTORY_SEPARATOR.$basename.'.pdf';
                }
            }
            if (! $inputs) {
                return $results;
            }

            $profile = str_replace('\\', '/', $workspace.DIRECTORY_SEPARATOR.'profile');
            $uri = (str_starts_with($profile, '/') ? 'file://' : 'file:///')
                .str_replace('%3A', ':', implode('/', array_map('rawurlencode', explode('/', $profile))));
            // Symfony's default environment can omit Windows variables in web requests.
            $environment = PHP_OS_FAMILY === 'Windows' ? getenv() : null;
            $process = new Process([
                $binary, '-env:UserInstallation='.$uri, '--headless', '--norestore',
                '--convert-to', 'pdf:writer_pdf_Export', '--outdir', $workspace, ...array_values($inputs),
            ], $workspace, env: $environment, timeout: 45 + 5 * (count($inputs) - 1));
            try {
                $process->run();
            } catch (ProcessTimedOutException $exception) {
                report($exception);
            }

            foreach (array_keys($inputs) as $source) {
                $document = $pending[$source];
                $pdf = $document['output'];
                $cached = $document['cached'];
                if (is_file($pdf) && file_get_contents($pdf, false, null, 0, 5) === '%PDF-') {
                    if ($draftOutput !== null) {
                        if (copy($pdf, $draftOutput)) {
                            clearstatcache(true, $draftOutput);
                            $results[$source] = $draftOutput;
                        }
                        continue;
                    }
                    $this->publish($pdf, $cached);
                }
                clearstatcache(true, $cached);
                if ($draftOutput === null && is_file($cached)) {
                    $results[$source] = $cached;
                }
            }
            if (count($results) < count($sources)) {
                Log::warning('Quality Forms renderer could not prepare every preview.', [
                    'exit_code' => $process->getExitCode(),
                    'stderr' => Str::limit($process->getErrorOutput(), 500),
                ]);
            }
        } catch (\Throwable $exception) {
            report($exception);
        } finally {
            File::deleteDirectory($workspace);
        }

        return $results;
    }

    private function publish(string $pdf, string $cached): void
    {
        if (is_file($cached)) {
            return;
        }

        $staged = tempnam(dirname($cached), 'preview-');
        if ($staged === false) {
            return;
        }

        try {
            if (copy($pdf, $staged)) {
                // Keep the cache atomic if another request is rendering the same document.
                @rename($staged, $cached);
            }
        } finally {
            if (is_file($staged)) {
                unlink($staged);
            }
        }
    }
}
