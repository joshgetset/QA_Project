<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QualityFormTemplate extends Model
{
    protected $fillable = ['settings', 'created_by', 'document_id', 'applies_to_files', 'preview_document'];

    protected $casts = ['settings' => 'array', 'disabled_at' => 'datetime', 'applies_to_files' => 'boolean'];

    public static function current(?int $documentId = null): ?self
    {
        $latest = self::where('document_id', $documentId)->latest('id')->first();

        return $latest?->disabled_at === null ? $latest : null;
    }

    public static function effectiveSettings(?self $shared, ?self $file, int $documentId): ?array
    {
        $sharedSettings = $shared?->applies_to_files
            ? array_intersect_key($shared->settings ?? [], ['header' => true, 'footer' => true, 'document_fields' => true])
            : [];
        foreach (['header', 'footer'] as $part) {
            if (isset($sharedSettings[$part])) {
                $sharedSettings[$part]['existing_content_only'] = true;
            }
        }
        $fileSettings = array_intersect_key($file?->settings ?? [], ['header' => true, 'footer' => true]);
        $settings = array_replace($sharedSettings, $fileSettings);
        $fields = array_replace(
            $sharedSettings['document_fields'][$documentId] ?? [],
            $file?->settings['document_fields'][$documentId] ?? []
        );
        unset($settings['document_fields']);
        if ($fields && isset($settings['footer'])) {
            $settings['document_fields'] = [$documentId => $fields];
        }

        return $settings ?: null;
    }
}
