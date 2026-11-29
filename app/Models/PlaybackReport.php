<?php

namespace App\Models;

use App\Library\PlaybackReports;
use Illuminate\Database\Eloquent\Model;

/**
 * One report of an episode playing, kept a short while for the rule of
 * the next episode ({@see PlaybackReports}, its only reader
 * and writer).
 */
class PlaybackReport extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'began_at' => 'immutable_datetime',
            'stopped_at' => 'immutable_datetime',
            'counts_at' => 'immutable_datetime',
            'counted' => 'boolean',
        ];
    }
}
