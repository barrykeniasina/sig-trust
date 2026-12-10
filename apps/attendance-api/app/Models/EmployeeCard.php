<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A printed QR card. The QR holds a token signed with a card key (see CardTokens). */
class EmployeeCard extends Model
{
    protected $primaryKey = 'card_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['card_id', 'employee_id', 'kid', 'status', 'issued_at', 'expires_at', 'issued_by',
        'ended_at', 'ended_by', 'end_reason'];

    protected function casts(): array
    {
        return ['issued_at' => 'datetime', 'expires_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'employee_id');
    }

    /** Card number as printed: XXXX-XXXX-XXXX. */
    public function printedNumber(): string
    {
        return implode('-', str_split($this->card_id, 4));
    }
}
