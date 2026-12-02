<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaskView extends Model
{
    protected $fillable = ['user_id', 'task_list_id', 'name', 'settings'];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = ['settings' => 'array'];
}
