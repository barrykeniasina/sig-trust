<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An officer's leave request: supervisor decision, then HR (if the type needs it). */
class LeaveRequest extends Model
{
    public const UPDATED_AT = null;

    public const PENDING = ['pending_supervisor', 'pending_hr'];

    protected $hidden = ['annual_form'];

    /** Earlier versions, oldest first. */
    public function versions()
    {
        return $this->hasMany(LeaveRequestVersion::class)->orderBy('round');
    }

    public function currentRecord()
    {
        return $this->hasOne(LeaveRecord::class, 'leave_request_id')->current();
    }

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['employee_id', 'leave_type_id', 'start_date', 'end_date', 'days', 'reason', 'status', 'requested_by',
        'supervisor_decided_by', 'supervisor_decided_at', 'supervisor_note', 'hr_decided_by', 'hr_decided_at', 'hr_note',
        'cancelled_by', 'cancelled_at', 'cancel_note'];

    protected function casts(): array
    {
        return ['annual_form' => 'encrypted:array', 'start_date' => 'date', 'end_date' => 'date', 'days' => 'float', 'leave_type_id' => 'integer',
            'supervisor_decided_by' => 'integer', 'hr_decided_by' => 'integer', 'requested_by' => 'integer',
            'supervisor_decided_at' => 'datetime', 'hr_decided_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'employee_id');
    }

    public function type()
    {
        return $this->belongsTo(LeaveType::class, 'leave_type_id');
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function supervisorDecider()
    {
        return $this->belongsTo(User::class, 'supervisor_decided_by');
    }

    public function hrDecider()
    {
        return $this->belongsTo(User::class, 'hr_decided_by');
    }

    /** Approved annual leave still on record: the officer may download its certificate and letter. */
    public function hasCertificate(): bool
    {
        return $this->status === 'approved' && $this->type->code === 'annual' && $this->currentRecord?->category === 'annual';
    }

    public function isPending(): bool
    {
        return in_array($this->status, self::PENDING, true);
    }
}
