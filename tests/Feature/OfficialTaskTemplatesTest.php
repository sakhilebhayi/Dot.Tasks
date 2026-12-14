<?php

namespace Tests\Feature;

use App\Livewire\Tasks\ManageTemplates;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Services\RecurrenceEditor;
use App\Services\TaskRecurrenceService;
use App\Services\TaskTemplates;
use App\Support\OfficialTaskTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\CreatesTeamFixtures;
use Tests\TestCase;

class OfficialTaskTemplatesTest extends TestCase
{
    use CreatesTeamFixtures;
    use RefreshDatabase;

    private function templates(object $f, string $who = 'editor')
    {
        return Livewire::actingAs($f->{$who})->test(ManageTemplates::class)->set('board', (string) $f->list->id);
    }

    public function test_the_official_set_is_well_formed(): void
    {
        $names = [];

        foreach (OfficialTaskTemplates::all() as $key => $official) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $key);
            $this->assertLessThanOrEqual(120, mb_strlen($official['name']), $key);
            $this->assertContains($official['priority'], Task::PRIORITIES, $key);
            $this->assertNotEmpty($official['subtasks'], $key);
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', (string) $official['process'], $key);
            if ($official['recurrence'] !== null) {
                $this->assertArrayHasKey($official['recurrence']['kind'], RecurrenceEditor::KINDS, $key);
                $this->assertGreaterThanOrEqual(1, $official['recurrence']['every'], $key);
            }
            $this->assertDoesNotMatchRegularExpression('/\bfree\b/i', json_encode($official), $key);
            $names[] = $official['name'];
        }

        $this->assertSame(count($names), count(array_unique($names)));
        $this->assertCount(8, array_filter(OfficialTaskTemplates::all(), fn (array $o) => $o['starter']));
        $this->assertGreaterThanOrEqual(6, count(array_filter(OfficialTaskTemplates::all(), fn (array $o) => $o['recurrence'] !== null)));
    }

    public function test_an_official_template_is_used_without_copying_and_its_task_repeats(): void
    {
        Carbon::setTestNow('2026-12-14 09:00:00');
        $f = $this->teamFixture();

        $this->templates($f)->assertSee('Official templates')->assertSee('Monthly stock count')->assertSee('Repeats every month')
            ->call('useOfficial', 'monthly-stock-count')->assertSee('Made "Count the stock" on Fixture board.');

        $this->assertSame(0, TaskTemplate::count());
        $task = Task::where('title', 'Count the stock')->sole();
        $this->assertSame('2026-12-16', $task->due_date->toDateString());
        $this->assertSame(['monthly', 1, 'due_date', 'skip'], [$task->recurrence_type, $task->recurrence_interval, $task->recurrence_anchor, $task->recurrence_missed]);
        $this->assertCount(4, $task->subtasks);

        $task->update(['status' => 'done']);
        $next = app(TaskRecurrenceService::class)->spawnNextOccurrence($task->fresh());
        $this->assertSame('2027-01-16', $next->due_date->toDateString());
        Carbon::setTestNow();
    }

    public function test_yearly_and_quarterly_rules_land_on_the_task(): void
    {
        $f = $this->teamFixture();

        $yearly = app(TaskTemplates::class)->apply(app(TaskTemplates::class)->official('yearly-strategy-review'), $f->list, $f->editor);
        $quarterly = app(TaskTemplates::class)->apply(app(TaskTemplates::class)->official('quarterly-supplier-review'), $f->list, $f->editor);
        $oneOff = app(TaskTemplates::class)->apply(app(TaskTemplates::class)->official('employee-onboarding'), $f->list, $f->editor);

        $this->assertSame(['monthly', 12], [$yearly->recurrence_type, $yearly->recurrence_interval]);
        $this->assertSame(['monthly', 3], [$quarterly->recurrence_type, $quarterly->recurrence_interval]);
        $this->assertNull($oneOff->recurrence_type);
    }

    public function test_copying_keeps_what_the_team_wrote(): void
    {
        $f = $this->teamFixture();
        TaskTemplate::create(['team_id' => $f->team->id, 'name' => 'Weekly staff meeting', 'title' => 'Ours', 'priority' => 'low']);

        $this->templates($f)->call('copyOfficial', 'weekly-staff-meeting')->assertSee('Copied as "Weekly staff meeting (copy)".')
            ->call('copyOfficial', 'weekly-staff-meeting')->assertSee('Copied as "Weekly staff meeting (copy 2)".');

        $this->assertSame('Ours', TaskTemplate::where('name', 'Weekly staff meeting')->sole()->title);
        $copy = TaskTemplate::where('name', 'Weekly staff meeting (copy)')->sole();
        $this->assertSame(['kind' => 'weekly', 'every' => 1], $copy->recurrence);
        $this->assertSame($f->editor->id, $copy->created_by);
    }

    public function test_a_viewer_uses_official_templates_but_cannot_copy_them(): void
    {
        $f = $this->teamFixture();

        Livewire::actingAs($f->viewer)->test(ManageTemplates::class)->assertDontSee('Copy Weekly staff meeting')
            ->call('copyOfficial', 'weekly-staff-meeting')->assertForbidden();
        $this->assertSame(0, TaskTemplate::count());
    }

    /** T7: an official template can never put work on another business's board, nor a copy in its templates. */
    public function test_official_templates_stay_inside_the_team_using_them(): void
    {
        $f = $this->teamFixture();
        $theirs = $f->outsider->currentTeam;
        $theirBoard = $theirs->taskLists()->create(['owner_id' => $f->outsider->id, 'name' => 'Their board']);

        $this->templates($f)->set('board', (string) $theirBoard->id)
            ->call('useOfficial', 'weekly-staff-meeting')
            ->call('copyOfficial', 'weekly-staff-meeting');

        $this->assertSame(0, $theirBoard->tasks()->count());
        $this->assertSame(0, TaskTemplate::where('team_id', $theirs->id)->count());
        $this->assertSame($f->team->id, Task::where('title', 'Run the weekly staff meeting')->sole()->taskList->team_id);
        $this->assertSame($f->team->id, TaskTemplate::sole()->team_id);

        Livewire::actingAs($f->outsider)->test(ManageTemplates::class)
            ->assertDontSee('Weekly staff meeting (copy)')->assertSee('No templates of your own yet.');
    }

    public function test_an_unknown_official_template_is_not_found(): void
    {
        $f = $this->teamFixture();

        $this->templates($f)->call('useOfficial', 'castle')->assertNotFound();
        $this->templates($f)->call('copyOfficial', 'castle')->assertNotFound();
    }

    public function test_a_team_template_is_written_to_repeat_and_saving_a_recurring_task_keeps_its_rule(): void
    {
        $f = $this->teamFixture();

        $this->templates($f)->call('start')->set('name', 'Fortnightly check')->set('title', 'Check the plant')
            ->set('repeats', 'weekly')->set('repeatEvery', '2')->call('save')->assertHasNoErrors()->assertSee('Repeats every 2 weeks');
        $this->assertSame(['kind' => 'weekly', 'every' => 2], TaskTemplate::where('name', 'Fortnightly check')->sole()->recurrence);

        $this->templates($f)->call('start')->set('name', 'Bad')->set('title', 'Bad')->set('repeats', 'hourly')->call('save')->assertHasErrors('repeats');
        $this->templates($f)->call('start')->set('name', 'Bad')->set('title', 'Bad')->set('repeats', 'daily')->set('repeatEvery', '0')->call('save')->assertHasErrors('repeatEvery');

        $f->task->update(['recurrence_type' => 'monthly', 'recurrence_interval' => 24, 'recurrence_anchor' => 'due_date']);
        $saved = app(TaskTemplates::class)->fromTask($f->task->fresh(), 'Every two years', $f->editor);
        $this->assertSame(['kind' => 'yearly', 'every' => 2], $saved->recurrence);

        $this->templates($f)->call('start', $saved->id)->assertSet('repeats', 'yearly')->assertSet('repeatEvery', '2');
    }

    public function test_the_eight_starters_still_come_once_from_the_official_set(): void
    {
        $f = $this->teamFixture();

        $this->assertSame(8, app(TaskTemplates::class)->addStarters($f->team, $f->editor));
        $this->assertSame(0, app(TaskTemplates::class)->addStarters($f->team, $f->editor));
        $this->assertNull(TaskTemplate::where('name', 'Employee onboarding')->sole()->recurrence);
        $this->assertSame(0, TaskTemplate::where('name', 'Weekly staff meeting')->count());
    }

    /** T7 (Tasks walk): counts match their number ("1 checklist line"), and each row previews its steps before Use. */
    public function test_a_template_row_counts_in_words_that_fit_and_previews_its_steps(): void
    {
        $this->assertSame('3 subtasks, 1 checklist line, due after 2 days', OfficialTaskTemplates::summary(null, 3, 1, 2));
        $this->assertSame('Repeats every week. 1 subtask, 2 checklist lines', OfficialTaskTemplates::summary(['kind' => 'weekly', 'every' => 1], 1, 2, 0));
        $this->assertSame('No subtasks, no checklist, due after 1 day', OfficialTaskTemplates::summary(null, 0, 0, 1));

        $f = $this->teamFixture();
        TaskTemplate::create(['team_id' => $f->team->id, 'name' => 'Our close-out', 'title' => 'Close out', 'subtasks' => ['Count the till'], 'checklist' => ['Lights off', 'Alarm set']]);

        $this->templates($f)
            ->assertSee('3 subtasks, 1 checklist line, due after 2 days')->assertDontSee('1 checklist lines')
            ->assertSeeInOrder(['Customer follow-up', 'What it adds', 'Review the last contact', 'Call the customer', 'Record the outcome', 'Next step agreed'])
            ->assertSeeInOrder(['Our close-out', '1 subtask, 2 checklist lines', 'What it adds', 'Count the till', 'Lights off', 'Alarm set']);
    }
}
