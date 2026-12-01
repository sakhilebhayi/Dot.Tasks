<?php

namespace Tests\Feature\Ea3;

use App\Models\TaskRule;
use App\Notifications\TaskEventNotification;
use App\Services\TaskApprovals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreatesTeamFixtures;
use Tests\TestCase;

/** EA-3 E-04: rule-failure notices and approval answers reach only people still on the team. */
class MemberOnlyNoticesTest extends TestCase
{
    use CreatesTeamFixtures;
    use RefreshDatabase;

    public function test_a_rule_author_who_left_gets_no_failure_notice(): void
    {
        $f = $this->teamFixture();
        Notification::fake();
        $f->team->removeUser($f->admin);
        $rule = TaskRule::create([
            'team_id' => $f->team->id, 'created_by' => $f->admin->id, 'name' => 'Rule', 'trigger' => 'created',
            'conditions' => [], 'actions' => [['type' => 'priority', 'value' => 'urgent']], 'enabled' => true,
        ]);

        $f->list->tasks()->create(['title' => 'Secret title', 'status' => 'todo']);

        $this->assertStringContainsString('no longer on the team', $rule->runs()->sole()->error);
        Notification::assertNotSentTo($f->admin, TaskEventNotification::class);
    }

    public function test_an_approval_answer_does_not_reach_a_requester_who_left(): void
    {
        $f = $this->teamFixture();
        $approvals = app(TaskApprovals::class);
        $approval = $approvals->request($f->task, $f->admin, $f->editor)->fresh();
        $f->team->removeUser($f->editor);
        Notification::fake();

        $approvals->decide($approval, $f->admin, true);

        Notification::assertNotSentTo($f->editor, TaskEventNotification::class);
        $this->assertSame('approved', $approval->fresh()->status);
    }

    public function test_an_approval_answer_reaches_a_member_requester(): void
    {
        $f = $this->teamFixture();
        $approvals = app(TaskApprovals::class);
        $approval = $approvals->request($f->task, $f->admin, $f->editor)->fresh();
        Notification::fake();

        $approvals->decide($approval, $f->admin, false, 'Not yet');

        Notification::assertSentTo($f->editor, TaskEventNotification::class, fn ($n) => $n->title === 'Declined');
    }
}
