<?php

namespace App\Models;

use App\Models\Concerns\Archivable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaskList extends Model
{
    use Archivable;

    protected $fillable = ['team_id', 'owner_id', 'name', 'description', 'color', 'sort_order', 'is_inbox'];

    protected $casts = ['is_inbox' => 'boolean'];

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class)->orderBy('sort_order');
    }

    /** This board's columns, left to right. */
    public function columns(): HasMany
    {
        return $this->hasMany(TaskStatus::class)->orderBy('sort_order')->orderBy('id');
    }

    /** The column a task of this category goes in when nobody has said which. */
    public function columnFor(string $category): ?TaskStatus
    {
        return $this->columns->firstWhere('category', $category) ?? $this->columns->first();
    }

    /**
     * Waits until nobody else is moving cards on these boards, for the rest of the transaction. Call it first inside one: a move numbers a whole
     * column again, and two people doing that from different ends would each wait for the other, which MariaDB and PostgreSQL answer with an error.
     */
    public static function takeTurn(int ...$boards): void
    {
        // The board's columns, not the board: adding a card holds the board's own row (its foreign key), and would clash with that.
        TaskStatus::query()->toBase()->whereIn('task_list_id', $boards)->orderBy('id')->lockForUpdate()->pluck('id');
    }

    protected static function booted(): void
    {
        static::created(function (TaskList $board) {
            // Part of making the board, so not logged column by column.
            TaskStatus::withoutEvents(function () use ($board) {
                $order = 0;
                foreach (TaskStatus::DEFAULTS as $category => $name) {
                    $board->columns()->create(['name' => $name, 'category' => $category, 'sort_order' => ++$order]);
                }
            });
        });
    }
}
