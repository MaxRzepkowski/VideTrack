<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What an account was already told, kept apart from its inbox so neither
 * clean-up nor a deleted notification brings the same news again. A fact is
 * a row under its event key; a value that can change back (a release date,
 * a show's status) is a row under its subject holding the last key said. A
 * passing fact (a day's release, a title gone) carries the moment it may be
 * forgotten, which the expired-data clean-up honours.
 *
 * @property int $id
 * @property int $user_id
 * @property string $key
 * @property string|null $value
 * @property Carbon $said_at
 * @property Carbon|null $forget_at
 */
class NotificationMemory extends Model
{
    protected $table = 'notification_memory';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['said_at' => 'datetime', 'forget_at' => 'datetime'];
    }
}
