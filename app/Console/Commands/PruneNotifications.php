<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;

/**
 * EA-3 E-13: the notification centre keeps read notifications for 90 days and unread ones for 180, then deletes them,
 * so old task titles do not sit in the table for ever. Deletes in small batches (one short write each, as SQLite
 * likes). Maintenance, not mail: paused while the essential-only cron order is on (config/dot_cron.php).
 */
class PruneNotifications extends Command
{
    protected $signature = 'tasks:prune-notifications {--dry-run : Count what would go, delete nothing}';

    protected $description = 'Delete read notifications older than 90 days and unread ones older than 180 days.';

    public const READ_DAYS = 90;

    public const UNREAD_DAYS = 180;

    private const BATCH = 500;

    public function handle(): int
    {
        $old = fn (): Builder => DatabaseNotification::query()->where(fn (Builder $q) => $q
            ->where(fn (Builder $read) => $read->whereNotNull('read_at')->where('created_at', '<', now()->subDays(self::READ_DAYS)))
            ->orWhere(fn (Builder $unread) => $unread->whereNull('read_at')->where('created_at', '<', now()->subDays(self::UNREAD_DAYS))));

        if ($this->option('dry-run')) {
            $this->info($old()->count().' notification(s) would be deleted.');

            return self::SUCCESS;
        }

        $deleted = 0;
        while (($ids = $old()->limit(self::BATCH)->pluck('id'))->isNotEmpty()) {
            $deleted += DatabaseNotification::whereKey($ids->all())->delete();
        }

        $this->info("Deleted {$deleted} old notification(s).");

        return self::SUCCESS;
    }
}
