<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A drop the user took back: the entry left the history, the fact that it
 * stood is kept here so a source telling it again does not bring it back.
 * An explicit cycle keeps a correction local to that run.
 *
 * @property int $id
 * @property int $user_id
 * @property int $media_item_id
 * @property int|null $watch_cycle_id
 * @property Carbon|null $dropped_at the moment the drop taken back was dated; null for one without a date
 * @property Carbon $undone_at
 */
class UndoneDrop extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'dropped_at' => 'datetime',
            'undone_at' => 'datetime',
        ];
    }
}
