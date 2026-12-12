<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Why someone was absent on working days with no clock-in (kind "absence"), or late on one
 * day (kind "late"); see the absence_reasons and lateness_reasons migrations.
 */
class AbsenceReason extends Model
{
    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    /** code => label. Shown in the form, the list and the summary for the Director / PS. */
    public const REASONS = [
        'sick_certificate' => "Sick, with a doctor's report",
        'sick' => "Sick, no doctor's report",
        'medical_appointment' => 'Medical or dental appointment',
        'family' => 'Family emergency or bereavement',
        'official_duty' => 'Official duty away from the office',
        'transport_weather' => 'Transport, weather or disaster',
        'other' => 'Other',
    ];

    /** Reasons for arriving late (kind "late"), code => label. */
    public const LATE_REASONS = [
        'transport_weather' => 'Transport, weather or disaster',
        'medical_appointment' => 'Medical or dental appointment',
        'family' => 'Family emergency',
        'official_duty' => 'Official duty or a meeting elsewhere first',
        'sick' => 'Unwell',
        'other' => 'Other',
    ];

    public const KINDS = ['absence', 'late'];

    /** Reasons that need a document attached. */
    public const NEEDS_DOCUMENT = ['sick_certificate'];

    /** Longest period one reason covers, and how far back one may be given, in days. */
    public const MAX_DAYS = 31;

    public const MAX_AGE_DAYS = 365;

    /** Statuses that still count (a withdrawn or rejected reason no longer blocks the dates). */
    public const OPEN = ['pending', 'accepted'];

    public static function reasonsFor(string $kind): array
    {
        return $kind === 'late' ? self::LATE_REASONS : self::REASONS;
    }

    public static function labelFor(string $kind, string $code): string
    {
        return self::reasonsFor($kind)[$code] ?? $code;
    }

    protected $fillable = ['employee_id', 'kind', 'start_date', 'end_date', 'reason', 'note', 'status', 'submitted_by',
        'decided_by', 'decided_at', 'decision_note'];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'decided_at' => 'datetime',
            'submitted_by' => 'integer', 'decided_by' => 'integer'];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'employee_id');
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function documents()
    {
        return $this->hasMany(AbsenceDocument::class)->orderBy('id');
    }
}
