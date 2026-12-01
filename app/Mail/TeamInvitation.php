<?php

namespace App\Mail;

use Laravel\Jetstream\Mail\TeamInvitation as JetstreamTeamInvitation;

/** Jetstream's invitation with Dot.Tasks wording in the subject (EA-3 E-14); the body is emails/team-invitation. */
class TeamInvitation extends JetstreamTeamInvitation
{
    public function build()
    {
        return parent::build()->subject(__('You are invited to join :team on Dot.Tasks', ['team' => $this->invitation->team->name]));
    }
}
