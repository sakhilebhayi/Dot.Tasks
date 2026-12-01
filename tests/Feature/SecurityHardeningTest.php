<?php

namespace Tests\Feature;

use App\Broadcasting\TaskListChannelAuthorizer;
use App\Events\TaskBoardUpdated;
use App\Livewire\Dashboard;
use App\Services\InboxLists;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesTeamFixtures;
use Tests\TestCase;

/** EA-1 S-07, S-08, S-10, S-11: the smaller hardening items, each pinned by a test. */
class SecurityHardeningTest extends TestCase
{
    use CreatesTeamFixtures;
    use RefreshDatabase;

    public function test_a_member_cannot_open_the_admin_business_view_by_setting_the_property(): void
    {
        $f = $this->teamFixture();

        Livewire::actingAs($f->editor)->test(Dashboard::class)
            ->set('view', 'business')
            ->assertOk()
            ->assertSet('view', 'personal');

        Livewire::actingAs($f->admin)->test(Dashboard::class)->set('view', 'business')->assertSet('view', 'business');
    }

    public function test_an_unknown_dashboard_view_falls_back_to_mine_instead_of_failing(): void
    {
        $f = $this->teamFixture();

        Livewire::actingAs($f->admin)->test(Dashboard::class)->set('view', 'nope')->assertOk()->assertSet('view', 'personal');
        Livewire::withQueryParams(['view' => 'nope'])->actingAs($f->admin)->test(Dashboard::class)->assertOk()->assertSet('view', 'personal');
    }

    public function test_a_private_inbox_channel_is_open_to_its_owner_only(): void
    {
        $f = $this->teamFixture();
        $inbox = app(InboxLists::class)->for($f->editor, $f->team);

        $this->assertTrue(TaskListChannelAuthorizer::authorize($f->editor, $inbox->id));
        $this->assertFalse(TaskListChannelAuthorizer::authorize($f->owner, $inbox->id));
        $this->assertFalse(TaskListChannelAuthorizer::authorize($f->admin, $inbox->id));
        $this->assertTrue(TaskListChannelAuthorizer::authorize($f->viewer, $f->list->id), 'shared boards stay open to the team');
    }

    public function test_the_board_broadcast_carries_only_the_board_id(): void
    {
        $f = $this->teamFixture();

        $this->assertSame(['task_list_id' => $f->list->id], (new TaskBoardUpdated($f->list))->broadcastWith());
    }

    public function test_the_ecosystem_sign_in_is_throttled_per_address(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->assertNotSame(429, $this->post('/auth/ecosystem', ['token' => 'x'])->status());
        }

        $this->post('/auth/ecosystem', ['token' => 'x'])->assertStatus(429);
    }

    public function test_the_api_user_route_returns_only_id_name_and_email(): void
    {
        $f = $this->teamFixture();

        $this->actingAs($f->editor, 'sanctum')->getJson('/api/user')
            ->assertOk()
            ->assertExactJson(['id' => $f->editor->id, 'name' => $f->editor->name, 'email' => $f->editor->email]);
    }

    public function test_the_private_disk_is_never_served_by_url(): void
    {
        $this->assertFalse(config('filesystems.disks.local.serve'));
    }
}
