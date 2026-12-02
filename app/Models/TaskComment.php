<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaskComment extends Model
{
    /** What a removed comment that others had answered leaves behind, so their replies keep their place. */
    public const REMOVED = 'Comment removed';

    protected $fillable = ['task_id', 'user_id', 'body', 'parent_id', 'internal'];

    protected $casts = ['internal' => 'boolean'];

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

    /** A comment outlives its author's account (EA-1); the thread then names them as a former member. */
    public function authorName(): string
    {
        return $this->user?->name ?? 'Former member';
    }

    public function isRemoved(): bool
    {
        return $this->body === self::REMOVED;
    }

    /**
     * @return HasMany<TaskComment, $this>
     */
    public function replies(): HasMany
    {
        return $this->hasMany(TaskComment::class, 'parent_id')->orderBy('id');
    }
}
