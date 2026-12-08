<?php

namespace Tests\Unit;

use App\Models\ReportAutomationCycle;
use App\Services\Mail\ReportMailWindow;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReportMailWindowTest extends TestCase
{
    public static function calendarWindows(): array
    {
        return [
            'daily last second of next day' => ['daily', '2026-12-07', '2026-12-08 23:59:59', false, '2026-12-08 17:00:00'],
            'daily midnight closes window' => ['daily', '2026-12-07', '2026-12-09 00:00:00', true, '2026-12-08 17:00:00'],
            'daily cannot return after several days' => ['daily', '2026-12-07', '2026-12-12 08:00:00', true, '2026-12-08 17:00:00'],
            'weekly next Monday is allowed' => ['weekly', '2026-11-21', '2026-11-23 08:00:00', false, '2026-11-28 17:00:00'],
            'weekly following Saturday last second' => ['weekly', '2026-11-21', '2026-11-28 23:59:59', false, '2026-11-28 17:00:00'],
            'weekly third week is expired' => ['weekly', '2026-11-21', '2026-11-29 00:00:00', true, '2026-11-28 17:00:00'],
            'production November backlog' => ['weekly', '2026-11-21', '2026-12-07 17:23:51', true, '2026-11-28 17:00:00'],
        ];
    }

    #[DataProvider('calendarWindows')]
    public function test_calendar_deadline_uses_vietnam_time_and_never_restarts_from_queue_or_retry_dates(string $kind, string $end, string $now, bool $expired, string $deadlineUtc): void
    {
        config(['app.timezone' => 'UTC', 'reports.timezone' => 'Asia/Ho_Chi_Minh']);
        $this->travelTo(CarbonImmutable::parse($now, 'Asia/Ho_Chi_Minh')->utc());
        $cycle = new ReportAutomationCycle(['kind' => $kind, 'end_date' => $end,
            'created_at' => now(), 'updated_at' => now(), 'mail_due_at' => now()->addWeek()]);
        $this->assertSame($deadlineUtc, ReportMailWindow::expiresAt($cycle)->format('Y-m-d H:i:s'));
        $this->assertSame($expired, ReportMailWindow::expired($cycle));
        $this->travelBack();
    }
}
