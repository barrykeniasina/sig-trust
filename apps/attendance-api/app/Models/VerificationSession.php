<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class VerificationSession extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['terminal_id', 'action', 'nonce_hash', 'verifier_request_id', 'verifier_transaction_id',
        'state', 'failure_code', 'event_id', 'duplicate', 'expires_at', 'consumed_at'];

    protected $hidden = ['nonce_hash', 'verifier_transaction_id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'consumed_at' => 'datetime', 'duplicate' => 'boolean'];
    }

    public function terminal()
    {
        return $this->belongsTo(Terminal::class);
    }

    public function event()
    {
        return $this->belongsTo(AttendanceEvent::class, 'event_id');
    }
}
