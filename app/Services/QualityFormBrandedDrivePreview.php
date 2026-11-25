<?php

namespace App\Services;

use App\Jobs\PrepareQualityFormBrandedDrivePreview;
use App\Models\QualityFormDocument;
use App\Models\QualityFormTemplate;
use Illuminate\Support\Facades\DB;

class QualityFormBrandedDrivePreview
{
    public function sourceKey(QualityFormDocument $document): string
    {
        $settings = QualityFormTemplate::effectiveSettings(
            QualityFormTemplate::current(), QualityFormTemplate::current($document->id), $document->id
        );

        return hash('sha256', json_encode([$document->currentStoragePath(), $settings], JSON_THROW_ON_ERROR));
    }

    public function driveId(QualityFormDocument $document): ?string
    {
        $storage = app(QualityFormStorage::class);
        $currentId = $storage->driveId($document->currentStoragePath());
        if ($currentId === null) {
            return null;
        }
        $settings = QualityFormTemplate::effectiveSettings(
            QualityFormTemplate::current(), QualityFormTemplate::current($document->id), $document->id
        );
        if ($settings === null) {
            return $currentId;
        }

        $entry = DB::connection('qams_warehouse')->table('quality_form_document_catalog')
            ->where('document_id', $document->id)->whereNull('deleted_at')
            ->first(['branded_source_key', 'branded_drive_file_id']);
        if ($entry?->branded_drive_file_id && $entry->branded_drive_file_id !== $currentId) {
            return null;
        }
        if (! is_string($entry?->branded_source_key) || ! hash_equals($entry->branded_source_key, $this->sourceKey($document))) {
            return null;
        }

        return $currentId;
    }

    public function dispatch(QualityFormDocument $document): void
    {
        $settings = QualityFormTemplate::effectiveSettings(
            QualityFormTemplate::current(), QualityFormTemplate::current($document->id), $document->id
        );
        if ($settings !== null && strtolower(pathinfo($document->filename, PATHINFO_EXTENSION)) === 'docx'
            && app(QualityFormStorage::class)->driveId($document->currentStoragePath()) !== null) {
            PrepareQualityFormBrandedDrivePreview::dispatch($document->id);
        }
    }
}
