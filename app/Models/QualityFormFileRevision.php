<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QualityFormFileRevision extends Model
{
    protected $fillable = ['quality_form_document_id', 'saved_by', 'storage_path'];
}
