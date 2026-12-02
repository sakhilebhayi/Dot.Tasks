<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskRule;
use App\Services\Automations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schedule;
use Tests\Concerns\CreatesTeamFixtures;
use Tests\TestCase;

/**
 * EA-7: the small things that keep the platform clean: failed jobs are pruned, logs rotate, a security contact is
 * published, and a saved rule from another release cannot crash a run.
 */
class OperationsHygieneTest extends TestCase
{
    use CreatesTeamFixtures;
    use RefreshDatabase;

    public function test_failed_jobs_are_pruned_daily_after_thirty_days(): void
    {
        $this->artisan('schedule:list')->run();

        $event = collect(Schedule::events())->first(fn ($e) => str_contains((string) $e->command, 'queue:prune-failed'));

        $this->assertNotNull($event);
        $this->assertStringContainsString('--hours=720', (string) $event->command);
        $this->assertSame('10 4 * * *', $event->expression);
    }

    public function test_logs_rotate_by_default_and_a_security_contact_is_published(): void
    {
        $this->assertStringContainsString("env('LOG_STACK', 'daily')", file_get_contents(config_path('logging.php')));
        $this->assertStringContainsString('LOG_STACK=daily', file_get_contents(base_path('.env.example')));
        $this->assertFileExists(base_path('SECURITY.md'));

        $contact = file_get_contents(public_path('.well-known/security.txt'));
        $this->assertStringContainsString('Contact: mailto:', $contact);
        $this->assertMatchesRegularExpression('/Expires: (\d{4})-/', $contact);
        $this->assertGreaterThan(now()->year, (int) preg_match('/Expires: (\d{4})/', $contact, $m) ? (int) $m[1] : 0, 'the contact has not lapsed');
    }

    public function test_a_rule_with_a_condition_or_action_this_release_does_not_know_does_not_crash_the_run(): void
    {
        $f = $this->teamFixture();
        $rule = TaskRule::create(['team_id' => $f->team->id, 'name' => 'From another release', 'trigger' => 'created', 'match' => 'all', 'enabled' => true,
            'conditions' => [['field' => 'priority', 'op' => 'sounds_like', 'value' => 'x']], 'actions' => [['type' => 'teleport', 'value' => 'x']]]);

        $automations = app(Automations::class);
        $holds = new \ReflectionMethod($automations, 'holds');
        $holds->setAccessible(true);

        $this->assertFalse($holds->invoke($automations, ['field' => 'priority', 'op' => 'sounds_like', 'value' => 'x'], Task::find($f->task->id)));
        $this->assertFalse($holds->invoke($automations, ['field' => 'label', 'op' => 'sounds_like', 'value' => '1'], Task::find($f->task->id)));
        $this->assertNotNull($rule->id);
    }
}
