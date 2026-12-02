<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One call to the AI service: what was sent and what came back. Kept TASKS_AI_LOG_DAYS (default 180), then pruned. */
class AiBreakdownLog extends Model
{
    use MassPrunable;

    protected $fillable = ['task_id', 'user_id', 'prompt', 'response', 'tokens_used'];

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(max(1, (int) config('tasks.ai_log_days'))));
    }
}
