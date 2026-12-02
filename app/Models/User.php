<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function canImportQualityForms(): bool
    {
        $email = strtolower((string) $this->email);
        $adminEmail = config('access.admin_email');

        return ($adminEmail !== '' && hash_equals($adminEmail, $email))
            || in_array($email, config('quality_forms.importers'), true);
    }

    public function isQamsAdministrator(): bool
    {
        $adminEmail = config('access.admin_email');

        return $adminEmail !== '' && hash_equals($adminEmail, strtolower((string) $this->email));
    }

    public function canManageQualityForms(): bool
    {
        return $this->canImportQualityForms();
    }

    public function qualityFormRequests(): HasMany
    {
        return $this->hasMany(QualityFormRequest::class);
    }

    public function qualityFormDownloadRequests(): HasMany
    {
        return $this->hasMany(QualityFormDownloadRequest::class);
    }
}
