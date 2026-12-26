<?php

namespace App\Services\Leave;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class AnnualLeaveForm
{
    private const LEGACY_DETAILS = [
        'name', 'appointment', 'division', 'station', 'home_island', 'home_village', 'leave_address',
    ];

    private const FIELDS = [
        'years', 'applied', 'entitlement', 'deferred', 'travel_time', 'recuperation', 'earned', 'debits',
        'due', 'salary_advance', 'passages', 'departure_place', 'destination', 'quarters',
        'out_details', 'out_spouse', 'out_name', 'out_count', 'out_children', 'out_ages',
        'back_details', 'back_spouse', 'back_name', 'back_count', 'back_children', 'back_ages',
    ];

    public static function read(Request $request, string $code, string $end, ?array $previous = null): ?array
    {
        if (! $request->has('annual_form')) {
            return null;
        }
        if ($code !== 'annual') {
            throw ValidationException::withMessages(['annual_form' => 'Only annual leave accepts this form.']);
        }
        // Older clients include profile fields. Only retain details already on file.
        $legacy = array_intersect_key($previous ?? [], array_flip(self::LEGACY_DETAILS));
        if (is_array($request->input('annual_form'))) {
            $request->merge(['annual_form' => array_diff_key($request->input('annual_form'), array_flip(self::LEGACY_DETAILS))]);
        }
        $fields = array_merge(self::FIELDS, ['out_date', 'back_date', 'resume_date']);
        $rules = ['annual_form' => 'present|array:'.implode(',', $fields)];
        foreach (self::FIELDS as $field) {
            $max = match ($field) {
                'years', 'applied', 'entitlement', 'deferred', 'travel_time', 'recuperation', 'earned', 'debits', 'due' => 32,
                'departure_place', 'destination' => 100,
                default => 500,
            };
            $rules['annual_form.'.$field] = "nullable|string|max:$max";
        }
        $rules['annual_form.out_date'] = 'nullable|date_format:Y-m-d';
        $rules['annual_form.back_date'] = 'nullable|date_format:Y-m-d'
            .($request->filled('annual_form.out_date') ? '|after_or_equal:annual_form.out_date' : '');
        $rules['annual_form.resume_date'] = 'required|date_format:Y-m-d|after:'.$end;

        return $legacy + $request->validate($rules, [
            'annual_form.resume_date.after' => 'Resume duty after the last day away.',
            'annual_form.back_date.after_or_equal' => 'Return travel cannot precede departure.',
        ])['annual_form'];
    }
}
