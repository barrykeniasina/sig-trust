<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AttendanceEvent extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['verification_id', 'employee_id', 'site_id', 'terminal_id', 'event_type', 'occurred_at',
        'source', 'created_by', 'note', 'recorded_at'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'recorded_at' => 'datetime', 'site_id' => 'integer', 'created_by' => 'integer'];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'employee_id');
    }

    public function site()
    {
        return $this->belongsTo(Site::class)->withTrashed();
    }

    /**
     * Events that count: not voided by an approved correction, and not a card clock-in that
     * HR rejected after the photo check (only the clock-in that created the event voids it).
     */
    public function scopeEffective($query)
    {
        return $query->whereNotIn('id', fn ($q) => $q->select('event_id')->from('attendance_event_voids'))
            ->whereNotIn('id', fn ($q) => $q->select('event_id')->from('card_clock_ins')
                ->where('outcome', 'recorded')->where('review', 'rejected')->whereNotNull('event_id'));
    }
}
