<?php

namespace App\Actions\Scrobble;

use App\Catalog\ExternalIdResolver;
use App\Catalog\TitleStore;
use App\Enums\WebhookDeliveryStatus;
use App\Integrations\Scrobble\Data\ScrobbleEvent;
use App\Integrations\Scrobble\Data\ScrobbleOutcome;
use App\Integrations\Scrobble\DeliveryNote;
use App\Library\MutationContext;
use App\Library\MutationSource;
use App\Models\WebhookDelivery;
use App\Support\NotFoundAtService;
use App\Support\ServiceRejected;
use Throwable;

/**
 * One delivery taken to its end: the title placed, the event applied to the
 * library as coming from the endpoint's source, and the log row saying how
 * it went. A delivery that changes nothing is a normal outcome — the row says
 * which of the several nothings it was.
 */
final readonly class SettleDelivery
{
    /** What the endpoint card says when the last delivery could not be saved; the exception goes to the log. */
    public const SAVE_FAILED = 'integrations.the_last_delivery_could_not_be_saved';

    public function __construct(
        private ExternalIdResolver $resolver,
        private TitleStore $persist,
        private ApplyScrobbleEvent $apply,
        private MutationContext $mutations,
    ) {}

    /**
     * @param  WebhookDelivery  $delivery  with its endpoint and the endpoint's user loaded
     *
     * @throws Throwable a failure that may pass is logged on the row and rethrown, for the queue to try again
     */
    public function execute(WebhookDelivery $delivery, ScrobbleEvent $event): void
    {
        $endpoint = $delivery->webhookEndpoint;
        $user = $endpoint->user;

        try {
            $resolved = $this->resolver->resolve(
                $event->externalIds,
                $event->mediaKind,
                $user->preferredLocale(),
                $event->seasonNumber,
                $event->episodeNumber,
                $event->seriesExternalIds,
            );

            if ($resolved === null) {
                $this->settle($delivery, $event, WebhookDeliveryStatus::Unmatched, DeliveryNote::NoExternalIdMatch);

                return;
            }

            $item = $this->persist->persist($resolved->type, $resolved->ref, $user->preferredLocale(), $resolved->sourceId);

            $outcome = $this->mutations->run(
                MutationSource::scrobble($endpoint->source),
                fn (): ScrobbleOutcome => $this->apply->execute($user, $item, $event),
            );

            $this->settle($delivery, $event, $outcome->status, $outcome->note);

            $endpoint->forceFill(['last_error' => null])->save();
        } catch (NotFoundAtService) {
            // The provider no longer knows the title: asking again finds it no more.
            $this->settle($delivery, $event, WebhookDeliveryStatus::Unmatched, DeliveryNote::NoExternalIdMatch);
        } catch (ServiceRejected $e) {
            // Refused for good: the same request would be refused again, so
            // it is not; the log keeps why, the card only that it failed.
            report($e);
            $this->fail($delivery, $event);
        } catch (Throwable $e) {
            // Rethrown, so the worker reports it and tries again; the card
            // says only that saving failed — the message may carry a query.
            $this->fail($delivery, $event);

            throw $e;
        }
    }

    private function fail(WebhookDelivery $delivery, ScrobbleEvent $event): void
    {
        $this->settle($delivery, $event, WebhookDeliveryStatus::Error, DeliveryNote::ProcessingFailed);
        $delivery->webhookEndpoint->forceFill(['last_error' => self::SAVE_FAILED])->save();
    }

    private function settle(WebhookDelivery $delivery, ScrobbleEvent $event, WebhookDeliveryStatus $status, ?DeliveryNote $note): void
    {
        $delivery->forceFill([
            'status' => $status,
            'message' => $note?->value,
            'media_label' => $delivery->media_label ?? $event->label(),
        ])->save();
    }
}
