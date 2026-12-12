<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskList;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * GET /api/connect/v1/summary: counts of a business's shared tasks for a person in it, and never a task itself.
 */
class ConnectTasksSummaryTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = '22222222-2222-4222-8222-222222222222';

    private const STRANGER = '55555555-5555-4555-8555-555555555555';

    private FakeHub $hub;

    private Team $team;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['ecosystem.entitlement.check' => false, 'dotconnect.enabled' => true, 'dotconnect.platform' => 'tasks', 'dotconnect.hub' => FakeHub::URL, 'dotconnect.secret' => Str::random(40)]);
        $this->hub = (new FakeHub)->install();

        $this->owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::OWNER]);
        $this->team = Team::factory()->create(['user_id' => $this->owner->id, 'personal_team' => false, 'infodot_team_uuid' => self::COMPANY]);
        User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::STRANGER]);

        $board = TaskList::create(['team_id' => $this->team->id, 'owner_id' => $this->owner->id, 'name' => 'Shop']);
        $inbox = TaskList::create(['team_id' => $this->team->id, 'owner_id' => $this->owner->id, 'name' => 'Inbox', 'is_inbox' => true]);
        $make = fn (TaskList $list, array $at) => (new Task(['task_list_id' => $list->id, 'title' => 'Secret supplier call', 'status' => 'todo', 'priority' => 'medium', 'creator_id' => $this->owner->id]))
            ->forceFill($at)->save();

        $make($board, ['due_date' => now()->subDays(3)]);
        $make($board, ['due_date' => now()->subDay(), 'assignee_id' => $this->owner->id]);
        $make($board, ['due_date' => now()->addDays(2)]);
        $make($board, ['status' => 'done', 'completed_at' => now()->subDays(2)]);
        $make($inbox, ['due_date' => now()->subDays(5)]);
    }

    private function ask(string $person, string $company = self::COMPANY, string $use = 'on_behalf')
    {
        $claims = ['aud' => 'tasks', 'azp' => 'brain', 'sub' => $use === 'service' ? 'platform:brain' : $person, 'use' => $use, 'role' => 'owner', 'scope' => 'summary.read']
            + ($use === 'service' ? [] : ['company' => $company]);

        return $this->withToken($this->hub->pass($claims))->getJson('/api/connect/v1/summary'.($use === 'service' ? '?company='.$company : ''));
    }

    public function test_a_person_gets_counts_of_the_shared_work_and_no_task(): void
    {
        $response = $this->ask(self::OWNER)->assertOk()->assertJsonPath('company_uuid', self::COMPANY);

        $this->assertSame([
            'open' => 3, 'overdue' => 2, 'due_today' => 0, 'due_in_the_next_7_days' => 1,
            'open_with_nobody_assigned' => 2, 'open_for_this_person' => 1, 'done_in_the_last_30_days' => 1,
        ], $response->json('summary'));
        $this->assertStringNotContainsString('Secret supplier call', $response->getContent());
    }

    public function test_nobody_outside_the_business_and_no_platform_acting_as_itself_gets_counts(): void
    {
        $this->ask(self::STRANGER)->assertNotFound();
        $this->ask(self::OWNER, '99999999-9999-4999-8999-999999999999')->assertNotFound();
        $this->ask(self::OWNER, use: 'service')->assertNotFound();
    }
}
