<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** A stand-in for a supervisor who is away, from starts_on to ends_on (both included). */
class ActingSupervisor extends Model
{
    public const UPDATED_AT = null;

    /** The supervisor duties a stand-in takes on (from the away supervisor's role). */
    public const MODULES = ['reports', 'attendance_review', 'absence', 'leave_approval'];

    /** Longest stand-in period, in days. */
    public const MAX_DAYS = 180;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['supervisor_user_id', 'acting_user_id', 'starts_on', 'ends_on', 'note', 'created_by'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'cancelled_at' => 'datetime',
            'supervisor_user_id' => 'integer', 'acting_user_id' => 'integer', 'created_by' => 'integer'];
    }

    public function supervisor()
    {
        return $this->belongsTo(User::class, 'supervisor_user_id');
    }

    public function acting()
    {
        return $this->belongsTo(User::class, 'acting_user_id');
    }

    public static function today(): string
    {
        return Carbon::now(config('attendance.timezone'))->toDateString();
    }

    /** Not cancelled and covering $date (default: today, local time). */
    public function scopeInForce(Builder $query, ?string $date = null): Builder
    {
        $date ??= self::today();

        return $query->whereNull('cancelled_at')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date);
    }

    public function toPublic(): array
    {
        $today = self::today();

        return [
            'id' => $this->id,
            'supervisor' => ['id' => $this->supervisor_user_id, 'display_name' => $this->supervisor?->display_name, 'username' => $this->supervisor?->username],
            'acting' => ['id' => $this->acting_user_id, 'display_name' => $this->acting?->display_name, 'username' => $this->acting?->username],
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on->toDateString(),
            'note' => $this->note,
            'status' => $this->cancelled_at ? 'cancelled'
                : ($this->ends_on->toDateString() < $today ? 'ended' : ($this->starts_on->toDateString() > $today ? 'planned' : 'in_force')),
        ];
    }
}
