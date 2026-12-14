<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A shape of work a team repeats. */
class TaskTemplate extends Model
{
    protected $fillable = ['team_id', 'created_by', 'name', 'title', 'description', 'priority', 'assignee_id', 'due_in_days', 'estimated_minutes', 'subtasks', 'checklist', 'label_ids', 'recurrence', 'sort_order'];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = ['subtasks' => 'array', 'checklist' => 'array', 'label_ids' => 'array', 'recurrence' => 'array'];
}
