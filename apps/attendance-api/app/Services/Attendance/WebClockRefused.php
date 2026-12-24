<?php

namespace App\Services\Attendance;

/** A web clock-in or clock-out that is not allowed: the reason is an error code for the page. */
class WebClockRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
