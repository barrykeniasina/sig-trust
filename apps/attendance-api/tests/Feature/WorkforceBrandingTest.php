<?php

namespace Tests\Feature;

use App\Services\Attendance\SummaryPdf;
use App\Services\Microsoft\CalendarReader;
use Tests\TestCase;

class WorkforceBrandingTest extends TestCase
{
    public function test_current_and_historical_leave_events_are_ignored(): void
    {
        $reader = new CalendarReader;
        $event = ['id' => 'event', 'isAllDay' => true,
            'start' => ['dateTime' => '2026-12-25T00:00:00', 'timeZone' => 'UTC'],
            'end' => ['dateTime' => '2026-12-26T00:00:00', 'timeZone' => 'UTC'],
            'isCancelled' => false, 'showAs' => 'oof', 'sensitivity' => 'private'];
        $this->assertNotNull($reader->classify($event));
        foreach (['SIG TIME', 'SIG TAMS', 'SIG Workforce'] as $category) {
            $this->assertNull($reader->classify(['categories' => [$category]] + $event));
        }
    }

    public function test_report_logo_and_daily_pdf_render_offline(): void
    {
        $logo = SummaryPdf::logo();
        $this->assertStringStartsWith('data:image/png;base64,', $logo);
        $this->assertStringStartsWith('%PDF-', SummaryPdf::pdf('<img class="logo" src="'.$logo.'">SIG Workforce'));
        $this->assertStringStartsWith('%PDF-', SummaryPdf::daily([
            'from' => '2026-12-25', 'to' => '2026-12-25', 'days' => [], 'calendar' => false,
        ]));
    }
}
