<?php

namespace App\Jobs;

use App\Models\QualityFormDocument;
use App\Services\QualityFormBranding;
use App\Services\QualityFormBrandedDrivePreview;
use App\Services\QualityFormStorage;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PrepareQualityFormBrandedDrivePreview implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 180;
    public array $backoff = [30, 120];

    public function __construct(public int $documentId)
    {
        $this->onConnection('quality-form-previews');
    }

    public function uniqueId(): string
    {
        $document = QualityFormDocument::with('latestFileRevision')->find($this->documentId);

        return $document === null
            ? (string) $this->documentId
            : $this->documentId.'-'.$this->sourceKeyForUniqueJob($document);
    }

    private function sourceKeyForUniqueJob(QualityFormDocument $document): string
    {
        return app(\App\Services\QualityFormBrandedDrivePreview::class)->sourceKey($document);
    }

    public function handle(QualityFormBranding $branding, QualityFormBrandedDrivePreview $previews, QualityFormStorage $storage): void
    {
        Cache::lock('qf-branded-drive:'.$this->documentId, 300)->block(30, function () use ($branding, $previews, $storage) {
            $document = QualityFormDocument::with('latestFileRevision')->find($this->documentId);
            if ($document === null || strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) !== 'docx') {
                return;
            }
            $sourceLocation = $document->currentStoragePath();
            try {
                $key = $previews->sourceKey($document);
                $entry = DB::connection('qams_warehouse')->table('quality_form_document_catalog')
                    ->where('document_id', $document->id)->whereNull('deleted_at')->first();
                $sourceId = $storage->driveId($sourceLocation);
                if ($entry === null || $sourceId === null) {
                    return;
                }
                if ($entry->branded_source_key === $key
                    && (! $entry->branded_drive_file_id || $entry->branded_drive_file_id === $sourceId)) {
                    return;
                }

                $path = $branding->effectivePath($document);
                $stream = fopen($path, 'rb');
                if ($stream === false) {
                    throw new RuntimeException('Could not read the branded Word preview.');
                }
                try {
                    $storage->update($sourceLocation, $stream);
                } finally {
                    fclose($stream);
                }

                $published = DB::connection('qams_warehouse')->table('quality_form_document_catalog')
                    ->where('document_id', $document->id)->whereNull('deleted_at')
                    ->where('current_drive_file_id', $sourceId)
                    ->update(['branded_drive_file_id' => null, 'branded_source_key' => $key]);
                if (! $published) {
                    return;
                }
                if ($entry->branded_drive_file_id && $entry->branded_drive_file_id !== $sourceId) {
                    try {
                        $storage->discard('drive:'.$entry->branded_drive_file_id);
                    } catch (\Throwable $exception) {
                        report($exception);
                    }
                }
                if ($previews->sourceKey($document) !== $key) {
                    $document->unsetRelation('latestFileRevision');
                    $document->load('latestFileRevision');
                    $previews->dispatch($document);
                }
            } finally {
                $storage->releasePreviewSource($sourceLocation);
            }
        });
    }
}
