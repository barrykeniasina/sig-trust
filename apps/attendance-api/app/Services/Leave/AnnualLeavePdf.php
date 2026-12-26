<?php

namespace App\Services\Leave;

use App\Models\LeaveRecord;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\Attendance\SummaryPdf;
use App\Services\Organisation\OrgStructure;
use Illuminate\Support\Carbon;

final class AnnualLeavePdf
{
    public static function render(LeaveRequest $leave, LeaveRecord $record): string
    {
        $employee = $leave->employee;
        $units = collect(app(OrgStructure::class)->chain($employee->department_id));
        $ministry = $units->first(fn ($unit) => in_array($unit->kind, ['ministry', 'agency'], true));
        $form = $leave->annual_form ?? [];
        $final = User::findOrFail($record->created_by);
        $approval = $leave->supervisorDecider;
        if ($route = app(LeaveWorkflow::class)->route($leave)) {
            // A "complete" action can follow the officer granting leave.
            $approval = User::join('approval_tasks as t', 'users.id', '=', 't.decided_by')
                ->join('approval_route_steps as s', 's.id', '=', 't.step_id')
                ->where('t.request_id', $route->id)->where('t.decision', 'approve')->whereRaw("COALESCE(t.action, s.action) = 'approve'")
                ->orderByDesc('t.round')->orderByDesc('t.position')->first(['users.*']);
        } else {
            $approval = $final;
        }
        $date = fn ($value) => $value ? Carbon::parse($value)->format('d F Y') : 'Not recorded';

        return SummaryPdf::pdf(view('annual-leave', [
            'logo' => SummaryPdf::logo(),
            'coatOfArms' => 'data:image/png;base64,'.base64_encode(file_get_contents(resource_path('branding/sigcoa.png'))),
            'test' => app()->environment('local', 'testing'),
            'ministry' => $ministry?->name ?? 'SIG Workforce',
            'moft' => $ministry?->code === 'MOFT' || $ministry?->name === 'Ministry of Finance and Treasury',
            'name' => $employee->display_name,
            'division' => $form['division'] ?? $units->firstWhere('kind', 'division')?->name ?? $employee->division,
            'appointment' => $form['appointment'] ?? $employee->position_title ?? 'Not recorded',
            'reference' => 'AL-'.$leave->id.' / '.$employee->employee_id,
            'start' => $date($record->start_date),
            'year' => $record->start_date->year,
            'expires' => $date($record->end_date),
            'days' => $record->days,
            'resume' => $date($form['resume_date'] ?? null),
            'departure' => $date($form['out_date'] ?? null),
            'form' => $form,
            'approval' => ($approval ?? $final)->display_name,
            'final' => $final->display_name,
            'issued' => $record->created_at->copy()->setTimezone(config('attendance.timezone'))->format('d F Y'),
        ])->render());
    }
}
