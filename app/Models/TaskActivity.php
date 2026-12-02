<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line in a task's history. Rows are only ever added. */
class TaskActivity extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['task_id', 'user_id', 'kind', 'summary'];

    protected $casts = ['created_at' => 'datetime', 'by_former_member' => 'boolean'];

    /** Who wrote the line: the person, a former member whose account is gone, or the app itself. */
    public function authorName(): string
    {
        return $this->user?->name ?? ($this->by_former_member ? 'Former member' : 'Dot.Tasks');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
