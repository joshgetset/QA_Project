<?php

namespace App\Models;

use App\Services\QualityFormStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class QualityFormDocument extends Model
{
    use SoftDeletes;

    public const STATUSES = [
        'obsolete' => 'Obsolete',
        'cancelled' => 'Cancelled',
    ];

    protected $fillable = [
        'filename', 'source_folder', 'storage_path', 'sha256', 'size', 'imported_by', 'office_code', 'import_batch_id',
    ];

    public function latestFileRevision(): HasOne
    {
        return $this->hasOne(QualityFormFileRevision::class)->latestOfMany();
    }

    public function currentStoragePath(): string
    {
        return $this->latestFileRevision?->storage_path ?? $this->storage_path;
    }

    public function localPath(): string
    {
        return app(QualityFormStorage::class)->path($this->currentStoragePath());
    }

    public function getDisplayFilenameAttribute(): string
    {
        $filename = preg_replace('/\.docx$/i', '', $this->filename);

        if (mb_strtoupper($filename, 'UTF-8') !== $filename) {
            return $filename;
        }

        $filename = mb_convert_case(mb_strtolower($filename, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
        $filename = preg_replace('/\bQf(?=-)/u', 'QF', $filename);

        return preg_replace_callback(
            '/\b([[:alpha:]]+)([[:digit:]]+)/u',
            fn ($matches) => mb_strtoupper($matches[1], 'UTF-8').$matches[2],
            $filename
        );
    }

}
