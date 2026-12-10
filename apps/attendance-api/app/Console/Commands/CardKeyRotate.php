<?php

namespace App\Console\Commands;

use App\Services\Cards\CardTokens;
use App\Support\Audit;
use Illuminate\Console\Command;

/**
 * Retire the card signing key, for example if it may have leaked. Its private half is
 * destroyed; cards already printed keep working until they expire (cancel them to stop
 * that), but cannot be reprinted. The next card printed creates a new key.
 */
class CardKeyRotate extends Command
{
    protected $signature = 'sig:card-key-rotate';

    protected $description = 'Retire the QR card signing key; the next card printed creates a new one';

    public function handle(CardTokens $cards): int
    {
        $kid = $cards->rotate();
        if (! $kid) {
            $this->info('No active card key (none created yet).');

            return self::SUCCESS;
        }
        Audit::record('system:card-key-rotate', 'card.key_retired', 'card-key:'.$kid);
        $this->info("Card key $kid retired. Kiosks keep its public key until its cards expire.");

        return self::SUCCESS;
    }
}
