<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A date a history entry stood under before the user gave it another. A file
 * or a service read again still tells the entry by it.
 *
 * @property int $id
 * @property int $play_id
 * @property Carbon|null $watched_at null for an entry that had no date
 */
class EarlierPlayDate extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'watched_at' => 'datetime',
        ];
    }
}
