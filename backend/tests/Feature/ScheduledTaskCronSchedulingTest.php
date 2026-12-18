<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\ScheduledTask;
use App\Models\ScheduledTaskExecution;
use App\Services\ScheduledTaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Regression tests for cron-based scheduled task scheduling.
 *
 * Bug history: ScheduledTask::getNextRunAtAttribute() was registered as a
 * Laravel get-mutator for the "next_run_at" attribute, so every PHP read of
 * $task->next_run_at returned a freshly computed value instead of the stored
 * one. ScheduledTaskService::updateCronRunTime() compared the computed value
 * against itself, found them "equal", and never saved — the stored next_run_at
 * stayed frozen at its creation value. The SQL due-check (next_run_at <= now())
 * then remained true forever, so cron tasks re-ran every minute (via both the
 * in-process command path and the queued job path).
 *
 * Additionally, runDueTasks() recomputed next_run_at from now() *before* the
 * due-check, which would push the task one occurrence into the future and make
 * it never due at all. Both issues are covered here.
 */
class ScheduledTaskCronSchedulingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Create a task the way the API create path stores it:
     * next_run_at computed at creation time (first occurrence after creation).
     */
    private function createHourlyCronTask(): ScheduledTask
    {
        return ScheduledTask::create([
            'type' => 'change_setting',
            'cron_expression' => '0 * * * *',
            'options' => ['setting_key' => 'cron_test_flag', 'setting_value' => '1'],
            'active' => true,
            'executed' => false,
            'next_run_at' => '2026-03-01 11:00:00',
        ]);
    }

    public function test_hourly_cron_task_runs_at_scheduled_time_and_not_every_minute(): void
    {
        Carbon::setTestNow('2026-03-01 10:00:30');
        $task = $this->createHourlyCronTask();
        $service = app(ScheduledTaskService::class);

        // Before the scheduled hour: not due.
        Carbon::setTestNow('2026-03-01 10:59:30');
        $service->runDueTasks();
        $this->assertSame(0, ScheduledTaskExecution::where('scheduled_task_id', $task->id)->count());

        // At the scheduled time: runs exactly once.
        Carbon::setTestNow('2026-03-01 11:00:30');
        $service->runDueTasks();
        $this->assertSame(1, ScheduledTaskExecution::where('scheduled_task_id', $task->id)->count());
        $this->assertSame('1', Setting::firstWhere('name', 'cron_test_flag')->value);

        // next_run_at must advance to the following hour (stored value, not computed).
        $task->refresh();
        $this->assertSame(
            '2026-03-01 12:00:00',
            $task->getRawOriginal('next_run_at'),
            'next_run_at must be advanced after execution; a frozen value causes re-runs every minute'
        );

        // One minute later: must NOT run again (regression: frozen next_run_at
        // made the due-check true forever).
        Carbon::setTestNow('2026-03-01 11:01:30');
        $service->runDueTasks();
        $this->assertSame(
            1,
            ScheduledTaskExecution::where('scheduled_task_id', $task->id)->count(),
            'hourly cron task must not re-run every minute after its scheduled time'
        );

        // Next hour: due again.
        Carbon::setTestNow('2026-03-01 12:00:30');
        $service->runDueTasks();
        $this->assertSame(2, ScheduledTaskExecution::where('scheduled_task_id', $task->id)->count());
    }

    public function test_cron_task_with_missing_next_run_at_gets_computed_and_stored(): void
    {
        Carbon::setTestNow('2026-03-01 10:00:30');
        $task = ScheduledTask::create([
            'type' => 'change_setting',
            'cron_expression' => '30 * * * *',
            'options' => ['setting_key' => 'cron_test_flag2', 'setting_value' => '2'],
            'active' => true,
            'executed' => false,
            'next_run_at' => null,
        ]);

        $service = app(ScheduledTaskService::class);
        Carbon::setTestNow('2026-03-01 10:05:00');
        $service->runDueTasks();

        // The computed occurrence must be persisted (raw stored value), not just
        // recomputed on read.
        $task->refresh();
        $this->assertSame(
            '2026-03-01 10:30:00',
            $task->getRawOriginal('next_run_at'),
            'missing next_run_at must be computed from the cron expression and stored'
        );

        // Not due yet at 10:05 (next occurrence 10:30).
        $this->assertSame(0, ScheduledTaskExecution::where('scheduled_task_id', $task->id)->count());

        // At 10:30 it becomes due and runs.
        Carbon::setTestNow('2026-03-01 10:30:30');
        $service->runDueTasks();
        $this->assertSame(1, ScheduledTaskExecution::where('scheduled_task_id', $task->id)->count());
        $this->assertSame('2', Setting::firstWhere('name', 'cron_test_flag2')->value);
    }

    public function test_absolute_task_still_runs_when_due(): void
    {
        // Guard: the cron fixes must not break run_at-based tasks.
        Carbon::setTestNow('2026-03-01 10:00:00');
        $task = ScheduledTask::create([
            'type' => 'change_setting',
            'run_at' => '2026-03-01 10:05:00',
            'cron_expression' => null,
            'options' => ['setting_key' => 'cron_test_flag3', 'setting_value' => '3'],
            'active' => true,
            'executed' => false,
        ]);

        $service = app(ScheduledTaskService::class);

        Carbon::setTestNow('2026-03-01 10:04:00');
        $service->runDueTasks();
        $this->assertSame(0, ScheduledTaskExecution::where('scheduled_task_id', $task->id)->count());

        Carbon::setTestNow('2026-03-01 10:05:30');
        $service->runDueTasks();
        $this->assertSame(1, ScheduledTaskExecution::where('scheduled_task_id', $task->id)->count());
        $this->assertSame('3', Setting::firstWhere('name', 'cron_test_flag3')->value);
    }
}