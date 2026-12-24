<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A clock-in with a printed QR card from the kiosk tablet app (see CardClockInService), or a web
 * clock-in with photos (channel "web", no terminal; see WebClock, 1.1.25). Both go to Card reviews.
 */
class CardClockIn extends Model
{
    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['id', 'terminal_id', 'card_id', 'employee_id', 'event_type', 'occurred_at', 'received_at',
        'recorded_offline', 'clock_skew_seconds', 'outcome', 'refusal_reason', 'face_result', 'face_score', 'review',
        'reviewed_by', 'reviewed_at', 'review_note', 'photo', 'event_id', 'rejected_by', 'reopened_by', 'reopened_at',
        'reopen_note', 'server_face_result', 'server_face_score', 'channel', 'network_type', 'client_address', 'prompt',
        'prompt_result', 'turn_photo', 'photo_deleted_at'];

    protected $hidden = ['photo', 'turn_photo'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'received_at' => 'datetime', 'reviewed_at' => 'datetime',
            'reopened_at' => 'datetime', 'photo_deleted_at' => 'datetime', 'recorded_offline' => 'boolean', 'clock_skew_seconds' => 'integer', 'face_score' => 'float'];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'employee_id');
    }

    public function terminal()
    {
        return $this->belongsTo(Terminal::class);
    }
}
