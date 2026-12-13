<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeaveRecord extends Model
{
    protected $table = 'leave_and_duty';

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['employee_id', 'start_date', 'end_date', 'category', 'approval_reference', 'created_by',
        'leave_type_id', 'days', 'leave_request_id', 'cancelled_by', 'cancelled_at'];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'days' => 'float', 'leave_type_id' => 'integer', 'cancelled_at' => 'datetime'];
    }

    /** Approved leave goes into the person's Outlook calendar; cancelling removes it. */
    protected static function booted(): void
    {
        static::created(fn (LeaveRecord $r) => \App\Services\Microsoft\OutlookCalendar::soon([$r->id]));
        static::updated(function (LeaveRecord $r) {
            if ($r->wasChanged('cancelled_at') && $r->cancelled_at) {
                \App\Services\Microsoft\OutlookCalendar::soon([$r->id]);
            }
        });
    }

    /** Records that count (not cancelled). */
    public function scopeCurrent($query)
    {
        return $query->whereNull('cancelled_at');
    }

    public function type()
    {
        return $this->belongsTo(LeaveType::class, 'leave_type_id');
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'employee_id');
    }
}
