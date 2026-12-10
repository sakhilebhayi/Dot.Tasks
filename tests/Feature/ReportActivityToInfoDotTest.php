<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskList;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Business workspace W4: each company linked to InfoDot gets one complete report of its overdue and due-today tasks; each item goes to the
 * assignee who signed in through InfoDot, the owners and admins when the assignee did not, or everyone when nobody is assigned.
 */
class ReportActivityToInfoDotTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'tasks', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(10, 0));

        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data() + ['_platform' => $request->header('X-Dot-Platform')[0] ?? null];

            return Http::response(['saved' => count($request['items'])]);
        }]);
    }

    private function company(?string $uuid = self::COMPANY): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false]);
        $team->forceFill(['infodot_team_uuid' => $uuid])->save();
        $board = TaskList::create(['team_id' => $team->id, 'owner_id' => $owner->id, 'name' => 'Ops']);

        return [$owner, $board];
    }

    private function task(TaskList $board, User $by, string $title, ?string $due, array $over = []): Task
    {
        return Task::create($over + ['task_list_id' => $board->id, 'creator_id' => $by->id, 'title' => $title, 'status' => 'todo', 'due_date' => $due]);
    }

    public function test_overdue_and_due_today_tasks_are_reported_to_the_right_people(): void
    {
        [$owner, $board] = $this->company();
        $linked = User::factory()->create(['infodot_user_uuid' => self::PERSON]);
        $local = User::factory()->create();

        $this->task($board, $owner, 'Send the quote', '2026-12-08', ['assignee_id' => $linked->id]);
        $this->task($board, $owner, 'Call the supplier', '2026-12-10', ['assignee_id' => $local->id]);
        $this->task($board, $owner, 'Check stock', '2026-12-09');
        $this->task($board, $owner, 'Later', '2026-12-20');
        $this->task($board, $owner, 'Already done', '2026-12-01', ['status' => 'done']);
        $this->task($board, $owner, 'No date', null);

        $this->artisan('tasks:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports);
        $report = $this->reports[0];
        $this->assertSame(self::COMPANY, $report['company']);
        $this->assertTrue($report['complete']);
        $this->assertSame('tasks', $report['_platform']);

        $items = collect($report['items'])->keyBy('title');
        $this->assertSame(['Send the quote', 'Check stock', 'Call the supplier'], $items->keys()->all());
        $this->assertSame(['Overdue since 8 Dec', 'high', 'person', self::PERSON], [$items['Send the quote']['what'], $items['Send the quote']['priority'], $items['Send the quote']['audience'], $items['Send the quote']['person']]);
        $this->assertSame(['Due today', 'normal', 'approvers'], [$items['Call the supplier']['what'], $items['Call the supplier']['priority'], $items['Call the supplier']['audience']]);
        $this->assertArrayNotHasKey('person', $items['Call the supplier']);
        $this->assertSame('everyone', $items['Check stock']['audience']);
        $this->assertStringContainsString('task='.Task::where('title', 'Check stock')->value('id'), $items['Check stock']['url']);
    }

    public function test_a_company_with_nothing_due_still_reports_and_unlinked_teams_are_left_out(): void
    {
        $this->company();
        $this->company(null);

        $this->artisan('tasks:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports);
        $this->assertSame([], $this->reports[0]['items']);
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        $this->company();
        config(['dotconnect.enabled' => false]);
        $this->artisan('tasks:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->artisan('tasks:report-activity')->expectsOutputToContain('1 not reached')->assertSuccessful();
    }

    public function test_each_report_carries_the_company_figures_and_each_item_its_kind_and_due_date(): void
    {
        [$owner, $board] = $this->company();
        $this->task($board, $owner, 'Late', '2026-12-08', ['assignee_id' => $owner->id]);
        $this->task($board, $owner, 'Today', '2026-12-10');
        $this->task($board, $owner, 'Busy', '2026-12-20', ['status' => 'in_progress', 'assignee_id' => $owner->id]);
        $this->task($board, $owner, 'Done Monday', null, ['status' => 'done', 'completed_at' => '2026-12-07 09:00:00']);
        $this->task($board, $owner, 'Done last week', null, ['status' => 'done', 'completed_at' => '2026-12-04 09:00:00']);
        $this->task($board, $owner, 'Nobody', null);

        $this->artisan('tasks:report-activity')->assertSuccessful();

        $figures = collect($this->reports[0]['summary'])->mapWithKeys(fn ($f) => [$f['label'] => [$f['count'], $f['tone']]])->all();
        $this->assertSame([
            'Overdue' => [1, 'attention'], 'Due today' => [1, 'warning'], 'In progress' => [1, 'normal'],
            'Done this week' => [1, 'good'], 'Nobody assigned' => [2, 'warning'],
        ], $figures);

        $items = collect($this->reports[0]['items'])->keyBy('title');
        $this->assertSame(['overdue', '2026-12-08'], [$items['Late']['kind'], $items['Late']['due']]);
        $this->assertSame(['due_today', '2026-12-10'], [$items['Today']['kind'], $items['Today']['due']]);
    }
}
