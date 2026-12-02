<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Str;

class AuditLog
{
    /** While set, rows are written as done by this actor ("InfoDot"), not by whoever's request it happens to be. */
    private static ?string $actingAs = null;

    public static function as(string $actor, \Closure $work): mixed
    {
        $before = self::$actingAs;
        self::$actingAs = $actor;

        try {
            return $work();
        } finally {
            self::$actingAs = $before;
        }
    }

    /**
     * Who did it is the person signed in; a scheduled run has nobody. $actor names something that is not a person
     * ("InfoDot"), and then no person is recorded. The company's name, the person's name and, inside a web request,
     * the address and browser are written with the row, so the record still reads after any of them is deleted.
     */
    public static function record(int|Team $team, string $action, string $what, ?string $actor = null): void
    {
        $actor ??= self::$actingAs;
        $teamModel = $team instanceof Team ? $team : Team::find($team);
        $user = $actor === null ? auth()->user() : null;
        $inRequest = ! app()->runningInConsole() && request() !== null;

        AuditEvent::create([
            'team_id' => $team instanceof Team ? $team->id : $team,
            'team_name' => $teamModel?->name,
            'user_id' => $user?->getAuthIdentifier(),
            'user_name' => $actor ?? $user?->name,
            'action' => $action,
            'what' => Str::limit($what, 290),
            'ip' => $inRequest ? request()->ip() : null,
            'agent' => $inRequest ? Str::limit((string) request()->userAgent(), 190, '') : null,
        ]);
    }

    /**
     * Something a person did for themselves (sign in, sign out), recorded against the company they are working in.
     * Nobody with no company has anywhere to be recorded.
     */
    public static function forPerson(User $user, string $action, string $what): void
    {
        // An account deleted a moment ago still signs out in the same request: there is nobody left to name.
        if (! User::whereKey($user->getKey())->exists()) {
            return;
        }

        $team = $user->currentTeam ?? $user->allTeams()->first();

        if ($team !== null && Team::whereKey($team->getKey())->exists()) {
            self::record($team, $action, $what);
        }
    }
}
