<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DayPlan extends Model
{
    protected $fillable = ['user_id', 'task_id', 'day', 'position'];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = ['day' => 'date'];
}
