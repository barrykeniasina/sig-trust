<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CorrectionRequest extends Model
{
    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['employee_id', 'kind', 'original_event_id', 'proposed_event_type', 'proposed_occurred_at',
        'reason', 'status', 'requested_by', 'decided_by', 'decided_at', 'decision_note', 'resulting_event_id'];

    protected function casts(): array
    {
        return ['proposed_occurred_at' => 'datetime', 'decided_at' => 'datetime', 'requested_by' => 'integer', 'decided_by' => 'integer'];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'employee_id');
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function originalEvent()
    {
        return $this->belongsTo(AttendanceEvent::class, 'original_event_id');
    }
}
