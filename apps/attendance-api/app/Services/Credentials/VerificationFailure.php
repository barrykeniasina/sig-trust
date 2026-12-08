<?php

namespace App\Services\Credentials;

/** A presentation that must not create attendance. The reason is a stable code shown to kiosks. */
class VerificationFailure extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct($detail ?: $reason);
    }
}
