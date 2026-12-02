<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One time a rule fired on a task: what is waiting, what happened, and why not. */
class TaskRuleRun extends Model
{
    public const LABELS = ['waiting' => 'Waiting', 'needs_approval' => 'Needs approval', 'done' => 'Done', 'failed' => 'Failed', 'declined' => 'Declined', 'running' => 'Running', 'cancelled' => 'Cancelled'];

    protected $fillable = ['task_rule_id', 'task_id', 'event_key', 'status', 'run_at', 'attempts', 'summary', 'error', 'decided_by'];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = ['run_at' => 'datetime'];

    /**
     * @return BelongsTo<TaskRule, $this>
     */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(TaskRule::class, 'task_rule_id');
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
