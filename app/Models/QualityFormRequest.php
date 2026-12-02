<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QualityFormRequest extends Model
{
    public const STATUSES = [
        'pending' => 'Pending review',
        'reviewed' => 'Reviewed',
        'declined' => 'Declined',
    ];

    protected $fillable = [
        'user_id', 'title', 'office_code', 'details', 'status',
    ];

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
