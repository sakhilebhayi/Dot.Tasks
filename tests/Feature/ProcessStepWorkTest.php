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
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Work contract 0.4 in Dot.Tasks (InfoDot knowledge to execution, Phase 3): a process step becomes one task with its
 * assignee, due date and checklist, shows where it came from, reports "done" to InfoDot, and is refused for someone
 * who may not add tasks in that business.
 */
class ProcessStepWorkTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = '22222222-2222-4222-8222-222222222222';

    private const MEMBER = '33333333-3333-4333-8333-333333333333';

    private const VIEWER = '44444444-4444-4444-8444-444444444444';

    private FakeHub $hub;

    private Team $team;

    private User $owner;

    private User $member;

    private string $source;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        config([
            'ecosystem.entitlement.check' => false,
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'tasks',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        $this->hub = (new FakeHub)->install();

        $this->owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::OWNER]);
        $this->team = Team::factory()->create(['user_id' => $this->owner->id, 'personal_team' => false, 'name' => 'Northwind', 'infodot_team_uuid' => self::COMPANY]);
        $this->member = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::MEMBER]);
        $this->team->users()->attach($this->member, ['role' => 'editor']);

        $this->says(self::OWNER, 'Olu', 'owner');
        $this->says(self::MEMBER, 'Mia', 'editor');
        $this->source = 'infodot:process-step:'.Str::uuid();
    }

    /** What InfoDot says about a person in Northwind. */
    private function says(string $uuid, string $name, string $role): void
    {
        $this->hub->people[$uuid] = [
            'contract' => 1, 'platform' => 'tasks',
            'person' => ['uuid' => $uuid, 'status' => 'active', 'name' => $name, 'email' => Str::lower($name).'@example.test', 'email_verified' => true],
            'active_company_uuid' => self::COMPANY,
            'companies' => [['uuid' => self::COMPANY, 'name' => 'Northwind', 'personal' => false, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'member' : $role,
                'access' => ['allowed' => true, 'reason' => null]]],
        ];
    }

    private function send(string $for = self::OWNER, array $order = []): TestResponse
    {
        $pass = $this->hub->pass(['aud' => 'tasks', 'sub' => $for, 'use' => 'on_behalf', 'company' => self::COMPANY, 'role' => 'owner', 'scope' => 'work.create']);

        return $this->withToken($pass)->postJson('/api/connect/v1/work', $order + [
            'source' => $this->source,
            'title' => 'Send the welcome letter',
            'instructions' => 'Use the template.',
            'assignee' => self::MEMBER,
            'due_on' => '2026-12-10',
            'checklist' => ['Have ready: The signed quote'],
            'link' => 'https://infodot.test/business/x/processes/runs/1#step-1',
            'context' => 'Taking on a new client (step 1)',
        ]);
    }

    public function test_a_step_becomes_one_task_on_the_processes_board(): void
    {
        $this->send()->assertCreated()->assertJson(['source' => $this->source, 'status' => 'open']);
        $this->send()->assertCreated();

        $this->assertSame(1, Task::where('source', $this->source)->count(), 'A step sent twice makes one task.');
        $task = Task::where('source', $this->source)->firstOrFail();
        $this->assertSame($this->member->id, $task->assignee_id);
        $this->assertSame($this->owner->id, $task->creator_id);
        $this->assertSame('2026-12-10', $task->due_date->toDateString());
        $this->assertSame(['Have ready: The signed quote'], $task->checklistItems()->pluck('title')->all());
        $this->assertSame('Processes', TaskList::find($task->task_list_id)->name);
        $this->assertSame($this->team->id, TaskList::find($task->task_list_id)->team_id);
    }

    public function test_finishing_the_task_reports_done_with_who_did_it(): void
    {
        $this->send()->assertCreated();
        $task = Task::where('source', $this->source)->firstOrFail();

        $this->actingAs($this->member);
        $task->forceFill(['status' => 'done', 'completed_by' => $this->member->id])->save();
        app()->terminate();

        $this->assertCount(1, $this->hub->workUpdates);
        $this->assertSame($this->source, $this->hub->workUpdates[0]['source']);
        $this->assertSame('done', $this->hub->workUpdates[0]['status']);
        $this->assertSame(self::MEMBER, $this->hub->workUpdates[0]['done_by']);
    }

    public function test_the_status_check_answers_for_this_business_only(): void
    {
        $this->send()->assertCreated();
        Task::where('source', $this->source)->firstOrFail()->delete();
        $pass = $this->hub->pass(['aud' => 'tasks', 'scope' => 'work.read']);

        $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => self::COMPANY, 'sources' => [$this->source]])
            ->assertOk()->assertJsonPath("work.{$this->source}.status", 'cancelled');
        $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => '99999999-9999-4999-8999-999999999999', 'sources' => [$this->source]])
            ->assertOk()->assertJsonPath('work', []);
    }

    public function test_someone_who_may_not_add_tasks_is_refused(): void
    {
        $viewer = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::VIEWER]);
        $this->team->users()->attach($viewer, ['role' => 'viewer']);
        $this->says(self::VIEWER, 'Vic', 'viewer');

        $this->send(self::VIEWER)->assertStatus(422)->assertExactJson(['error' => 'refused', 'reason' => 'not_allowed']);
        $this->assertSame(0, Task::count());
    }

    public function test_a_business_or_assignee_this_platform_does_not_know_is_refused(): void
    {
        $this->send(self::OWNER, ['assignee' => '55555555-5555-4555-8555-555555555555'])
            ->assertStatus(422)->assertJson(['reason' => 'assignee_not_in_company']);

        $this->team->forceFill(['infodot_team_uuid' => null])->save();
        $this->send()->assertStatus(422)->assertJson(['reason' => 'company_not_here']);
        $this->assertSame(0, Task::count());
    }

    public function test_the_task_shows_where_it_came_from(): void
    {
        $this->send()->assertCreated();
        $task = Task::where('source', $this->source)->firstOrFail();

        $this->actingAs($this->member)->get(route('task-lists.show', ['taskList' => $task->task_list_id, 'task' => $task->id]))
            ->assertOk()->assertSee('From a process in InfoDot: Taking on a new client (step 1)')->assertSee('Open the run in InfoDot');
    }

    public function test_the_task_leads_to_help_with_its_step(): void
    {
        $this->send()->assertCreated();
        $task = Task::where('source', $this->source)->firstOrFail();
        $help = 'https://infodot.test/steps/'.Str::afterLast($this->source, ':').'/help';

        $this->assertSame($help, $task->stepHelpUrl());
        $this->actingAs($this->member)->get(route('task-lists.show', ['taskList' => $task->task_list_id, 'task' => $task->id]))
            ->assertOk()->assertSee('Help with this step')->assertSee($help, false);
    }

    public function test_only_a_step_from_infodot_has_help(): void
    {
        $this->send()->assertCreated();
        $task = Task::where('source', $this->source)->firstOrFail();

        foreach ([['source_url' => null], ['source_url' => 'http://infodot.test/x'], ['source_url' => 'javascript:alert(1)'], ['source' => 'brain:action:'.Str::uuid()], ['source' => null]] as $change) {
            $this->assertNull((clone $task)->forceFill($change)->stepHelpUrl());
        }
    }
}
