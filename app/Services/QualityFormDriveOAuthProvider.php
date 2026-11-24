<?php

namespace App\Services;

use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\InvalidStateException;

class QualityFormDriveOAuthProvider extends GoogleProvider
{
    protected function getAuthUrl($state)
    {
        return $this->buildAuthUrlFromBase('https://accounts.google.com/o/oauth2/v2/auth', $state);
    }

    public function exchangePickerCode(): array
    {
        if ($this->hasInvalidState()) {
            throw new InvalidStateException();
        }

        return $this->getAccessTokenResponse($this->getCode());
    }
}
