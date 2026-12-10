<?php

namespace Tests\Feature;

use App\Support\EssentialCron;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

class EssentialCronTest extends TestCase
{
    public function test_every_named_email_job_is_still_scheduled(): void
    {
        $labels = collect(app(Schedule::class)->events())
            ->map(fn ($event) => strtolower(($event->command ?? '').' '.($event->description ?? '')));

        $this->assertIsArray(config('dot_cron.essential'));

        foreach ((array) config('dot_cron.essential') as $needle) {
            $this->assertTrue(
                $labels->contains(fn (string $label): bool => str_contains($label, strtolower((string) $needle))),
                "dot_cron.essential names '{$needle}' but no scheduled job matches it."
            );
        }
    }

    public function test_non_email_jobs_are_skipped_while_essential_only_is_on(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        foreach ($schedule->events() as $event) {
            if (! EssentialCron::isEssential($event)) {
                $this->assertFalse($event->filtersPass($this->app), ($event->description ?: $event->command).' must be paused.');
            }
        }

        $this->assertNotEmpty(EssentialCron::needles());
    }

    public function test_the_status_command_reports_the_switch(): void
    {
        config(['dot_cron.essential_only' => false]);
        $this->artisan('dot:cron-status')->expectsOutputToContain('OFF (everything runs)')->assertSuccessful();

        config(['dot_cron.essential_only' => true]);
        $this->artisan('dot:cron-status')->expectsOutputToContain('ON (non-email jobs paused)')->assertSuccessful();
    }

    /** The jobs that must keep running under the owner's order, and the ones that must not, by name. */
    private const KEPT = ['scheduler-heartbeat', 'queue-heartbeat', 'tasks:check-due-soon', 'tasks:run-rules', 'tasks:report-activity'];

    private const PAUSED = ['tasks:detect-escalation-candidates', 'tasks:publish-metrics', 'tasks:purge-removed', 'model:prune', 'tasks:prune-notifications'];

    private function find(Schedule $schedule, string $name): Event
    {
        $event = collect($schedule->events())->first(
            fn (Event $event): bool => str_contains(strtolower(($event->command ?? '').' '.($event->description ?? '')), $name)
        );
        $this->assertNotNull($event, "No scheduled job is called {$name}.");

        return $event;
    }

    private function assertKeptAndSkipped(Schedule $schedule): void
    {
        foreach (self::KEPT as $name) {
            $this->assertTrue($this->find($schedule, $name)->filtersPass($this->app), "{$name} must keep running.");
        }
        foreach (self::PAUSED as $name) {
            $this->assertFalse($this->find($schedule, $name)->filtersPass($this->app), "{$name} must be paused.");
        }
    }

    public function test_the_named_email_jobs_and_heartbeats_are_kept_and_the_rest_skipped(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        $this->assertKeptAndSkipped($schedule);
    }

    public function test_the_schedule_run_listener_applies_the_order(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        $this->assertTrue($this->find($schedule, 'tasks:purge-removed')->filtersPass($this->app), 'Nothing is skipped before schedule:run starts.');

        event(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput));

        $this->assertKeptAndSkipped($schedule);
    }

    public function test_other_commands_do_not_apply_the_order(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);

        event(new CommandStarting('migrate', new ArrayInput([]), new NullOutput));

        $this->assertTrue($this->find($schedule, 'tasks:purge-removed')->filtersPass($this->app));
    }

    public function test_is_paused_follows_the_switch_and_the_list(): void
    {
        config(['dot_cron.essential_only' => true]);
        $this->assertTrue(EssentialCron::isPaused('tasks:detect-escalation-candidates'));
        $this->assertFalse(EssentialCron::isPaused('tasks:run-rules'));
        $this->assertFalse(EssentialCron::isPaused('tasks:check-due-soon'));

        config(['dot_cron.essential_only' => false]);
        $this->assertFalse(EssentialCron::isPaused('tasks:detect-escalation-candidates'));
    }
}
