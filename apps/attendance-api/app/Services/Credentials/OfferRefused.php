<?php

namespace App\Services\Credentials;

class OfferRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function status(): int
    {
        return $this->reason === 'ISSUER_UNAVAILABLE' ? 503 : 409;
    }
}
