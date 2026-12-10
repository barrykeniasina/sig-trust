<?php

namespace App\Services\Cards;

use App\Models\EmployeeCard;

/** A card token that must not be accepted; $reason is the API error code. */
final class CardRejected extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly ?EmployeeCard $card = null)
    {
        parent::__construct($reason);
    }
}
