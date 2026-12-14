<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProcessedPaddleEvent extends Model
{
    protected $fillable = ['event_id', 'event_type'];
}
