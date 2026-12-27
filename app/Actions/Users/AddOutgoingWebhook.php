<?php

namespace App\Actions\Users;

use App\Exceptions\OutgoingWebhookLimitReached;
use App\Integrations\OutgoingWebhooks\Data\OutgoingWebhookSettings;
use App\Models\OutgoingWebhook;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A new address the user's library is told about, named after its host
 * unless named, up to the number one account keeps. The webhook is written
 * before it is counted: the write takes the database's lock, so two requests
 * at once cannot both slip under the limit.
 */
final readonly class AddOutgoingWebhook
{
    public function execute(User $user, OutgoingWebhookSettings $settings): OutgoingWebhook
    {
        $webhook = new OutgoingWebhook([
            'url' => $settings->url ?? throw new InvalidArgumentException('A new webhook needs its address.'),
            'secret' => $settings->secret ?? throw new InvalidArgumentException('A new webhook needs its secret.'),
            'events' => $settings->events ?? throw new InvalidArgumentException('A new webhook needs its events.'),
            ...($settings->enabled === null ? [] : ['enabled' => $settings->enabled]),
        ]);
        $webhook->label = $webhook->nameFrom($settings->label);

        return DB::transaction(function () use ($user, $webhook): OutgoingWebhook {
            $user->outgoingWebhooks()->save($webhook);

            if ($user->outgoingWebhooks()->count() > OutgoingWebhook::PER_USER) {
                throw new OutgoingWebhookLimitReached;
            }

            return $webhook;
        });
    }
}
