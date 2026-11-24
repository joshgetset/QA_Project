<?php

namespace App\Jobs;

use App\Models\QualityFormDocument;
use App\Services\QualityFormBranding;
use App\Services\QualityFormPdfPreview;
use App\Services\QualityFormStorage;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

class PrepareQualityFormPreview implements ShouldQueue, ShouldBeUnique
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
        return (string) $this->documentId;
    }

    public function handle(QualityFormPdfPreview $preview, QualityFormBranding $branding, QualityFormStorage $storage): void
    {
        $document = QualityFormDocument::with('latestFileRevision')->find($this->documentId);
        if ($document === null) {
            return;
        }

        try {
            $ready = $preview->prepareDocuments([$document], $branding);
            if (! isset($ready[$document->id])) {
                throw new RuntimeException("Could not prepare the PDF preview for Quality Form {$document->id}.");
            }
        } finally {
            $storage->releasePreviewSource($document->currentStoragePath());
        }
    }
}
