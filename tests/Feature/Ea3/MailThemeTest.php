<?php

namespace Tests\Feature\Ea3;

use App\Mail\TeamInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Tests\TestCase;

/** EA-3 E-14: Dot.Tasks mail looks like Dot.Tasks, says so in plain words, and keeps a plain-text part. */
class MailThemeTest extends TestCase
{
    use RefreshDatabase;

    private function invitation(): TeamInvitation
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $invitation = $owner->currentTeam->teamInvitations()->create(['email' => 'new@example.test', 'role' => 'editor']);

        return new TeamInvitation($invitation);
    }

    public function test_the_invitation_is_branded_plain_and_has_a_text_part(): void
    {
        config(['app.name' => 'Laravel']);
        $mail = $this->invitation();

        $html = $mail->render();
        $this->assertStringContainsString('Dot.Tasks', $html);
        $this->assertStringNotContainsString('<title>Laravel', $html);
        $this->assertStringContainsString('Accept the invitation', $html);
        $this->assertStringNotContainsString('laravel.com/img', $html);
        $this->assertStringNotContainsString('You have been invited to join', $html, 'Jetstream copy is gone');
        $this->assertStringContainsString('#171815', $html, 'ink from DESIGN.md, inlined');

        $mail->build();
        $this->assertStringContainsString('on Dot.Tasks', $mail->subject);

        $text = (string) app(Markdown::class)->renderText($mail->markdown, $mail->buildViewData());
        $this->assertStringContainsString('Accept the invitation', $text);
        $this->assertStringNotContainsString('<table', $text);
    }
}
