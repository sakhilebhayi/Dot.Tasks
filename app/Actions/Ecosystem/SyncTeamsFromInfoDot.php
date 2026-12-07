<?php

namespace App\Actions\Ecosystem;

use App\Models\Team;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\InfoDot\CompanyEntitlement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Jetstream\Events\TeamMemberRemoved;
use Laravel\Jetstream\Jetstream;
use Throwable;

/**
 * Applies the companies InfoDot says a person belongs to, on every sign-in.
 *
 * A company here is a team linked to an InfoDot team by uuid. Rules:
 * - Only people InfoDot lists as owner or admin of a company create its team here;
 *   an ordinary member is attached once it exists, so a member can never become
 *   the local owner of someone else's company.
 * - Membership and role follow InfoDot (owner and admin become admin, editor stays
 *   editor, anything else the least powerful role this app has).
 * - Companies InfoDot no longer lists for the person are detached, so removing
 *   someone in InfoDot removes their access here at their next sign-in.
 * - The company InfoDot says is active becomes the person's current team.
 * - Personal teams are never linked or removed.
 * - A company InfoDot marks as not holding this platform (`entitled` present and not true) is left exactly as it
 *   is: not created, not renamed, no membership or role change, not detached, and never made the current team.
 *   A reply with no `entitled` key (an older InfoDot) is treated as before.
 */
class SyncTeamsFromInfoDot
{
    /**
     * @param  array<string, mixed>  $identity  the redeem response
     * @param  bool  $followActive  what belongs to a sign-in: the company InfoDot says is active becomes the current
     *                              team, and a person on a refused workspace is moved off it (R-81: false when the same
     *                              rules are applied during a session, where the person stays where they are working)
     * @param  bool  $revoke  detach the person from companies InfoDot no longer lists (R-81: false when the caller
     *                        confirms each of those with InfoDot's membership question instead, see recheck)
     */
    public function __invoke(User $user, array $identity, bool $followActive = true, bool $revoke = true): void
    {
        // EA-4 (A-01): every membership and role change made here is recorded as InfoDot's, not the signed-in person's.
        AuditLog::as('InfoDot', fn () => $this->applyIdentity($user, $identity, $followActive, $revoke));
    }

    /**
     * @param  array<string, mixed>  $identity
     */
    private function applyIdentity(User $user, array $identity, bool $followActive, bool $revoke): void
    {
        $listed = collect($identity['teams'] ?? [])
            ->filter(fn ($t) => is_array($t) && filled($t['uuid'] ?? null) && ! ($t['personal'] ?? false))
            ->keyBy('uuid');

        $admitted = $listed->filter(fn ($t) => CompanyEntitlement::admits($t));
        $refused = $listed->keys()->diff($admitted->keys())->all();

        // Individuals hold the free core only: when InfoDot says the personal workspace does not hold this platform,
        // no workspace without an InfoDot company is a way in (see EnsureCompanyEntitled).
        $personalRefused = CompanyEntitlement::personalAnswer($identity) === false;

        DB::transaction(function () use ($user, $listed, $admitted, $refused, $personalRefused, $identity, $followActive, $revoke) {
            foreach ($admitted as $uuid => $info) {
                $this->apply($user, (string) $uuid, $info);
                $this->forgetCachedTeams($user);
            }

            // Everything InfoDot lists is kept, entitled or not: a company without the platform keeps its people.
            if ($revoke) {
                $this->revoke($user, $listed->keys()->all());
            }
            $this->forgetCachedTeams($user);

            if (! $followActive) {
                return;
            }

            $active = $identity['current_team_uuid'] ?? null;
            $team = $active && $admitted->has($active) ? Team::where('infodot_team_uuid', $active)->first() : null;

            if ($team && $user->belongsToTeam($team)) {
                $user->switchTeam($team);
            }

            $this->leaveRefusedWorkspace($user, $admitted->keys()->all(), $refused, $personalRefused);
        });
    }

    /**
     * The central (OIDC) sign-in carries no company list, so each company this person holds here is asked about one
     * by one (EA-1, S-02): someone InfoDot no longer lists leaves it, and a role follows InfoDot's. Companies are
     * never created here, and a person's own local team is never detached (logged instead). Any unknown answer,
     * including InfoDot being unreachable, leaves that membership exactly as it is and never blocks the sign-in.
     */
    public function recheck(User $user): void
    {
        AuditLog::as('InfoDot', fn () => $this->recheckMemberships($user));
    }

    /**
     * R-81: the same question for the named companies only, asked while the person works (InfoDot's answer about the
     * person no longer lists them). Nothing else differs from recheck, except that someone who leaves is announced as
     * any other departing member is (TeamMemberRemoved), so their open tasks in that company are left unassigned and
     * the removal is recorded once, by the usual listener.
     *
     * @param  list<string>  $companyUuids
     */
    public function recheckUnlisted(User $user, array $companyUuids): void
    {
        if ($companyUuids !== []) {
            AuditLog::as('InfoDot', fn () => $this->recheckMemberships($user, $companyUuids));
        }
    }

    /**
     * @param  list<string>|null  $only  null asks about every company the person holds here (the sign-in re-check)
     */
    private function recheckMemberships(User $user, ?array $only = null): void
    {
        if (blank($user->infodot_user_uuid)) {
            return;
        }

        try {
            $entitlement = app(CompanyEntitlement::class);
            $answers = [];

            // Asked before anything is written, so no write is held open across a network call.
            foreach ($user->allTeams()->filter(fn (Team $team) => filled($team->infodot_team_uuid) && ! $team->personal_team && ($only === null || in_array($team->infodot_team_uuid, $only, true))) as $team) {
                $answer = $entitlement->membership((string) $team->infodot_team_uuid, (string) $user->infodot_user_uuid);

                if ($answer !== null) {
                    $answers[] = [$team, $answer];
                }
            }

            if ($answers === []) {
                return;
            }

            DB::transaction(function () use ($user, $answers, $only) {
                foreach ($answers as [$team, $answer]) {
                    if ($team->user_id === $user->id) {
                        if (! $answer['member']) {
                            Log::warning('InfoDot no longer lists a company this person owns locally.', ['team_id' => $team->id, 'user_id' => $user->id]);
                        }

                        continue;
                    }

                    if (! $answer['member']) {
                        $team->users()->detach($user->id);

                        if ($only === null) {
                            AuditLog::record($team, 'member', 'Removed '.$user->name.' from the team (InfoDot no longer lists them)');
                        } else {
                            // EA-3 E-03: the same event as a removal in this app, so their open tasks there are unassigned.
                            TeamMemberRemoved::dispatch($team, $user);
                        }

                        if ($user->current_team_id === $team->id) {
                            $user->forceFill(['current_team_id' => null])->save();
                        }

                        continue;
                    }

                    $this->setRole($team, $user, $this->localRole((string) $answer['role']));
                }
            });

            $this->forgetCachedTeams($user);
        } catch (Throwable $e) {
            Log::warning('Re-checking InfoDot memberships failed; access is left as it is.', ['user_id' => $user->id, 'error' => class_basename($e)]);
        }
    }

    /**
     * A person whose current workspace InfoDot refused is moved to one it admitted: an admitted company they
     * belong to here, or failing that their personal workspace (unless InfoDot refused that too).
     *
     * @param  list<string>  $admitted
     * @param  list<string>  $refused
     */
    private function leaveRefusedWorkspace(User $user, array $admitted, array $refused, bool $personalRefused): void
    {
        $this->forgetCachedTeams($user);
        $current = $user->fresh()?->currentTeam;

        $onRefused = $current && (
            in_array($current->infodot_team_uuid, $refused, true)
            || ($personalRefused && ($current->personal_team || blank($current->infodot_team_uuid)))
        );

        if (! $onRefused) {
            return;
        }

        $teams = $user->allTeams();
        $target = $teams->first(fn ($team) => in_array($team->infodot_team_uuid, $admitted, true))
            ?? ($personalRefused ? null : $teams->first(fn ($team) => $team->personal_team && $team->user_id === $user->id));

        if ($target) {
            $user->switchTeam($target);
        }
    }

    /** Membership checks read relations cached on the model; reload after changing them. */
    private function forgetCachedTeams(User $user): void
    {
        $user->unsetRelation('teams')->unsetRelation('ownedTeams')->unsetRelation('currentTeam');
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private function apply(User $user, string $uuid, array $info): void
    {
        $role = (string) ($info['role'] ?? '');
        $team = Team::where('infodot_team_uuid', $uuid)->first();

        if (! $team) {
            if (! in_array($role, ['owner', 'admin'], true)) {
                return;
            }

            $team = Team::forceCreate([
                'user_id' => $user->id,
                'name' => (string) ($info['name'] ?? 'Company'),
                'personal_team' => false,
                'infodot_team_uuid' => $uuid,
            ]);
        } elseif (filled($info['name'] ?? null) && $team->name !== $info['name']) {
            $team->forceFill(['name' => $info['name']])->save();
        }

        if ($team->user_id === $user->id) {
            return; // the local owner needs no membership row
        }

        $localRole = $this->localRole($role);

        if ($user->belongsToTeam($team)) {
            $this->setRole($team, $user, $localRole);
        } else {
            $team->users()->attach($user->id, ['role' => $localRole]);
            AuditLog::record($team, 'member', 'Added '.$user->name.' to the team as '.$localRole);
        }
    }

    /** EA-4 (A-01): a role change is written with the old role and the new one. */
    private function setRole(Team $team, User $user, string $role): void
    {
        $old = DB::table('team_user')->where('team_id', $team->id)->where('user_id', $user->id)->value('role');

        if ($old === $role) {
            return;
        }

        $team->users()->updateExistingPivot($user->id, ['role' => $role]);
        AuditLog::record($team, 'member', 'Changed the role of '.$user->name.' from '.($old ?? 'none').' to '.$role);
    }

    /**
     * @param  list<string>  $keep
     */
    private function revoke(User $user, array $keep): void
    {
        $stale = $user->allTeams()->filter(fn ($team) => filled($team->infodot_team_uuid) && ! in_array($team->infodot_team_uuid, $keep, true));

        foreach ($stale as $team) {
            if ($team->user_id === $user->id) {
                // Cannot detach a team's owner; surface it instead of leaving it silent.
                Log::warning('InfoDot no longer lists a company this person owns locally.', ['team_id' => $team->id, 'user_id' => $user->id]);

                continue;
            }

            $team->users()->detach($user->id);
            // EA-3 E-03: the same event as a removal in this app, so their open tasks there are unassigned.
            TeamMemberRemoved::dispatch($team, $user);

            if ($user->current_team_id === $team->id) {
                $user->forceFill(['current_team_id' => null])->save();
            }
        }
    }

    private function localRole(string $infodotRole): string
    {
        $wanted = in_array($infodotRole, ['owner', 'admin'], true) ? 'admin' : ($infodotRole === 'editor' ? 'editor' : 'viewer');

        return Jetstream::findRole($wanted) ? $wanted : 'editor';
    }
}
