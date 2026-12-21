<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\PublicHoliday;
use App\Models\Shift;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Work schedules and public holidays (HR, admin). */
class ScheduleController extends Controller
{
    /** GET /schedules?year=: schedules with how many people and units use them, and the year's holidays. */
    public function index(Request $request)
    {
        $year = (int) ($request->validate(['year' => 'nullable|integer|min:2000|max:2100'])['year']
            ?? Carbon::now(config('attendance.timezone'))->year);
        $today = Carbon::now(config('attendance.timezone'))->toDateString();
        $people = DB::table('shift_assignments')->whereNull('deleted_at')->where('effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
            ->select('shift_id', DB::raw('count(*) as n'))->groupBy('shift_id')->pluck('n', 'shift_id');
        $units = Department::whereNotNull('shift_id')->select('shift_id', DB::raw('count(*) as n'))->groupBy('shift_id')->pluck('n', 'shift_id');

        return [
            'schedules' => Shift::orderByDesc('is_default')->orderBy('name')->get()->map(fn (Shift $s) => $s->toPublic() + [
                'people' => (int) ($people[$s->id] ?? 0),
                'units' => (int) ($units[$s->id] ?? 0),
            ]),
            'year' => $year,
            'holidays' => PublicHoliday::whereYear('holiday_date', $year)->orderBy('holiday_date')->orderBy('province')->get()
                ->map(fn (PublicHoliday $h) => [
                    'id' => $h->id,
                    'date' => $h->holiday_date->toDateString(),
                    'weekday' => $h->holiday_date->format('l'),
                    'name' => $h->name,
                    'province' => $h->province,
                ]),
            'provinces' => Department::PROVINCES,
        ];
    }

    public function store(Request $request)
    {
        $data = $this->validateSchedule($request);
        if ($data['is_default'] && ! $data['active']) {
            return response()->json(['error' => 'SCHEDULE_IN_USE'], 409);
        }
        $schedule = DB::transaction(function () use ($data) {
            if ($data['is_default']) {
                Shift::where('is_default', true)->update(['is_default' => false]);
            }

            return Shift::create($data);
        });
        Audit::record(Audit::actorFor($request->user()), 'schedule.created', 'schedule:'.$schedule->id, ['name' => $schedule->name, 'official_clock_out' => (bool) $schedule->auto_clock_out]);

        return response()->json(['id' => $schedule->id], 201);
    }

    public function update(Request $request, int $id)
    {
        $schedule = Shift::findOrFail($id);
        $data = $this->validateSchedule($request, $schedule);
        if ($schedule->is_default && ! $data['is_default']) {
            // There must always be a default: make another schedule the default instead.
            return response()->json(['error' => 'DEFAULT_REQUIRED'], 409);
        }
        if (! $data['active'] && ($data['is_default'] || $this->inUse($schedule))) {
            return response()->json(['error' => 'SCHEDULE_IN_USE'], 409);
        }
        DB::transaction(function () use ($schedule, $data) {
            if ($data['is_default'] && ! $schedule->is_default) {
                Shift::where('is_default', true)->update(['is_default' => false]);
            }
            $schedule->fill($data);
            $schedule->save();
        });
        Audit::record(Audit::actorFor($request->user()), 'schedule.updated', 'schedule:'.$schedule->id, ['name' => $schedule->name, 'official_clock_out' => (bool) $schedule->auto_clock_out]);

        return ['id' => $schedule->id];
    }

    public function storeHoliday(Request $request)
    {
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d',
            'name' => 'required|string|max:150',
            'province' => ['nullable', Rule::in(Department::PROVINCES)],
        ]);
        $province = $data['province'] ?? null;
        if (PublicHoliday::whereDate('holiday_date', $data['date'])->where('province', $province)->exists()) {
            return response()->json(['error' => 'HOLIDAY_EXISTS'], 409);
        }
        $holiday = PublicHoliday::create([
            'holiday_date' => $data['date'], 'name' => trim($data['name']), 'province' => $province, 'created_by' => $request->user()->id,
        ]);
        Audit::record(Audit::actorFor($request->user()), 'holiday.created', 'holiday:'.$holiday->id,
            ['date' => $data['date'], 'province' => $province]);

        return response()->json(['id' => $holiday->id], 201);
    }

    public function destroyHoliday(Request $request, int $id)
    {
        $holiday = PublicHoliday::findOrFail($id);
        Audit::record(Audit::actorFor($request->user()), 'holiday.removed', 'holiday:'.$holiday->id,
            ['date' => $holiday->holiday_date->toDateString(), 'name' => $holiday->name, 'province' => $holiday->province]);
        $holiday->forceFill(['deleted_by' => $request->user()->id])->save();
        $holiday->delete(); // soft: Administration → Deleted items restores it

        return response()->noContent();
    }

    private function inUse(Shift $schedule): bool
    {
        $today = Carbon::now(config('attendance.timezone'))->toDateString();

        return Department::where('shift_id', $schedule->id)->where('active', true)->exists()
            || DB::table('shift_assignments')->whereNull('deleted_at')->where('shift_id', $schedule->id)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))->exists();
    }

    private function validateSchedule(Request $request, ?Shift $schedule = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('shifts', 'name')->ignore($schedule?->id)],
            'start' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'end' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/', 'different:start'],
            'work_days' => 'required|array|min:1|max:7',
            'work_days.*' => 'integer|between:1,7|distinct',
            'break_minutes' => 'required|integer|min:0|max:240',
            'grace_minutes' => 'required|integer|min:0|max:120',
            'is_default' => 'sometimes|boolean',
            'active' => 'sometimes|boolean',
            'auto_clock_out' => 'sometimes|boolean',
        ]);
        $days = array_map('intval', $data['work_days']);
        sort($days);
        $fields = [
            'name' => trim($data['name']),
            'start_local' => $data['start'].':00',
            'end_local' => $data['end'].':00',
            'work_days' => implode(',', $days),
            'break_minutes' => $data['break_minutes'],
            'grace_minutes' => $data['grace_minutes'],
            'is_default' => (bool) ($data['is_default'] ?? $schedule?->is_default ?? false),
            'active' => (bool) ($data['active'] ?? true),
            'auto_clock_out' => (bool) ($data['auto_clock_out'] ?? $schedule?->auto_clock_out ?? false),
        ];
        // The break must leave some working time.
        if ((new Shift($fields))->scheduledMinutes() < 30) {
            abort(response()->json(['error' => 'VALIDATION_FAILED', 'errors' => ['break_minutes' => ['The break is longer than the working day.']]], 422));
        }

        return $fields;
    }
}
