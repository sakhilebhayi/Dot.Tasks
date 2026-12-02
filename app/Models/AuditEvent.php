<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** What changed how a business runs. Written once, never edited; work on one task is in that task's history instead. */
class AuditEvent extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $fillable = ['team_id', 'team_name', 'user_id', 'user_name', 'action', 'what', 'ip', 'agent'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * EA-4 (A-06): the log narrowed by what happened, who did it, when and a word in the text.
     *
     * @param  Builder<AuditEvent>  $query
     * @param  array{action?: string, person?: string, from?: string, to?: string, search?: string}  $filters
     * @return Builder<AuditEvent>
     */
    public function scopeFiltered(Builder $query, array $filters): Builder
    {
        $like = fn (string $text) => '%'.addcslashes($text, '%_\\').'%';

        return $query
            ->when(filled($filters['action'] ?? null), fn ($q) => $q->where('action', $filters['action']))
            ->when(filled($filters['person'] ?? null), fn ($q) => $filters['person'] === 'system'
                ? $q->whereNull('user_id')
                : $q->where('user_id', (int) $filters['person']))
            ->when(filled($filters['from'] ?? null), fn ($q) => $q->where('created_at', '>=', Carbon::parse($filters['from'])->startOfDay()->utc()))
            ->when(filled($filters['to'] ?? null), fn ($q) => $q->where('created_at', '<=', Carbon::parse($filters['to'])->endOfDay()->utc()))
            ->when(filled($filters['search'] ?? null), fn ($q) => $q->where('what', 'like', $like((string) $filters['search'])));
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subMonths((int) config('tasks.audit_months')));
    }
}
