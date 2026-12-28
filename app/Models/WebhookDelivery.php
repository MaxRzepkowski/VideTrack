<?php

namespace App\Models;

use App\Enums\WebhookDeliveryStatus;
use App\Integrations\Scrobble\DeliveryNote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One thing a source sent us, and what became of it. Kept even when nothing
 * came of it: "your media server posted, we could not place the title" is the
 * answer to almost every support question about scrobbling.
 *
 * @property int $id
 * @property int $webhook_endpoint_id
 * @property WebhookDeliveryStatus $status
 * @property bool|null $retrying
 * @property string|null $kind
 * @property string|null $media_label
 * @property string|null $message i18n key naming the reason
 * @property array<string, mixed>|null $payload
 * @property Carbon|null $created_at
 * @property-read WebhookEndpoint $webhookEndpoint
 */
class WebhookDelivery extends Model
{
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => WebhookDeliveryStatus::class,
            'payload' => 'array',
            'retrying' => 'boolean',
        ];
    }

    /**
     * An older queued job may already have failed once without knowing
     * whether that error was final. Let the worker settle it.
     *
     * @param  Builder<WebhookDelivery>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->where('status', WebhookDeliveryStatus::Received->value)
            ->orWhere(fn (Builder $failed) => $failed
                ->where('status', WebhookDeliveryStatus::Error->value)
                ->where('message', DeliveryNote::ProcessingFailed->value)
                ->where(fn (Builder $retry) => $retry->whereNull('retrying')->orWhere('retrying', true)));
    }

    /**
     * No worker can retry a synchronous delivery. Its sender can still
     * finish it by retransmitting the same body while the receipt lives.
     *
     * @param  Builder<WebhookDelivery>  $query
     */
    public function scopeWaitingForSender(Builder $query): void
    {
        $query->where('status', WebhookDeliveryStatus::Received->value)->where('retrying', false);
    }

    /**
     * @return BelongsTo<WebhookEndpoint, $this>
     */
    public function webhookEndpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class);
    }
}
