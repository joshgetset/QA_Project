<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

class QamsAccess
{
    public function isCurrentAdministrator(): bool
    {
        return Auth::user()?->canManageQualityForms() === true
            && $this->isConfiguredAdministrator(Auth::user());
    }

    public function administrator(): ?User
    {
        $impersonatorId = session('qams.impersonator_id');
        $administrator = $impersonatorId
            ? User::find($impersonatorId)
            : Auth::user();
        $configuredEmail = config('access.admin_email');

        if (! $administrator || $configuredEmail === '') {
            return null;
        }

        return $this->isConfiguredAdministrator($administrator)
            ? $administrator
            : null;
    }

    public function isImpersonating(): bool
    {
        return session()->has('qams.impersonator_id') && $this->administrator() !== null;
    }

    private function isConfiguredAdministrator(?User $user): bool
    {
        $configuredEmail = config('access.admin_email');

        return $user !== null && $configuredEmail !== ''
            && hash_equals($configuredEmail, strtolower((string) $user->email));
    }
}
