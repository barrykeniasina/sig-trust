<?php

namespace App\Services\Workflow;

/** A refused workflow action. $code is for the screens, the message for people. */
final class WorkflowException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
