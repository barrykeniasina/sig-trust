<?php

namespace App\Services\Identity;

/** Entra ID failure: $reason is a stable code for the UI, the message is for logs only. */
class EntraException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct($reason.($detail !== '' ? ": $detail" : ''));
    }
}
