<?php

namespace Tests\Feature\Ea3;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Jetstream\Http\Livewire\TeamMemberManager;
use Laravel\Jetstream\Mail\TeamInvitation;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/** EA-3 E-10: a mail server that refuses the invitation gives the admin a clear error and leaves no orphan invitation. */
class InvitationMailFailureTest extends TestCase
{
    use RefreshDatabase;

    private function breakTheMailer(): void
    {
        Mail::extend('broken', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('Connection could not be established with host smtp.test');
            }

            public function __toString(): string
            {
                return 'broken://';
            }
        });
        config(['mail.mailers.broken' => ['transport' => 'broken'], 'mail.default' => 'broken']);
    }

    public function test_a_refused_invitation_email_is_a_clear_error_and_withdraws_the_invitation(): void
    {
        $this->breakTheMailer();
        $owner = User::factory()->withPersonalTeam()->create();

        Livewire::actingAs($owner)
            ->test(TeamMemberManager::class, ['team' => $owner->currentTeam])
            ->set('addTeamMemberForm', ['email' => 'new.person@example.test', 'role' => 'editor'])
            ->call('addTeamMember')
            ->assertHasErrors(['email'])
            ->assertSee('The invitation email could not be sent');

        $this->assertDatabaseCount('team_invitations', 0);
    }

    public function test_a_working_mailer_sends_the_invitation_and_keeps_it(): void
    {
        Mail::fake();
        $owner = User::factory()->withPersonalTeam()->create();

        Livewire::actingAs($owner)
            ->test(TeamMemberManager::class, ['team' => $owner->currentTeam])
            ->set('addTeamMemberForm', ['email' => 'new.person@example.test', 'role' => 'editor'])
            ->call('addTeamMember')
            ->assertHasNoErrors();

        Mail::assertSent(TeamInvitation::class);
        $this->assertDatabaseCount('team_invitations', 1);
    }
}
