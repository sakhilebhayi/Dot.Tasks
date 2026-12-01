<?php

namespace App\Support;

use App\Models\Team;
use Illuminate\Support\Facades\DB;

/** Who is on which team, read in one query for a batch (the owner counts; Jetstream keeps the owner out of team_user). */
final class TeamMembers
{
    /**
     * @param  iterable<int>  $teamIds
     * @param  iterable<int>  $userIds
     * @return array<string, true> keyed "teamId:userId"
     */
    public static function pairs(iterable $teamIds, iterable $userIds): array
    {
        $teamIds = array_values(array_unique(array_map('intval', [...$teamIds])));
        $userIds = array_values(array_unique(array_map('intval', [...$userIds])));
        if ($teamIds === [] || $userIds === []) {
            return [];
        }

        $pairs = [];
        foreach (DB::table('team_user')->whereIn('team_id', $teamIds)->whereIn('user_id', $userIds)->get(['team_id', 'user_id']) as $row) {
            $pairs[$row->team_id.':'.$row->user_id] = true;
        }
        foreach (Team::whereIn('id', $teamIds)->whereIn('user_id', $userIds)->get(['id', 'user_id']) as $team) {
            $pairs[$team->id.':'.$team->user_id] = true;
        }

        return $pairs;
    }
}
