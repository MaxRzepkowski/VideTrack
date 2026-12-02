<?php

namespace App\Integrations\VideTrack\Backup;

use App\Models\CatalogEvent;
use App\Support\Payload;

/**
 * An event the user took off their calendar, by its coordinates at the
 * provider and the name it went by. A restore hides it again where the
 * instance knows the event; one it does not know yet stays visible.
 */
final readonly class BackupHiddenEvent implements BackupEntry
{
    public function __construct(
        public string $provider,
        public string $ref,
        public ?string $name,
    ) {}

    public static function of(CatalogEvent $event): self
    {
        return new self($event->provider, $event->ref, $event->name);
    }

    public function toArray(): array
    {
        return ['provider' => $this->provider, 'ref' => $this->ref, 'title' => $this->name];
    }

    /**
     * @param  array<mixed>  $entry
     *
     * @throws InvalidBackupEntry
     */
    public static function fromArray(array $entry): self
    {
        $provider = Payload::string($entry, 'provider');
        $ref = Payload::string($entry, 'ref');

        if ($provider === null || $ref === null) {
            throw InvalidBackupEntry::unidentified('import.skip_backup_event_incomplete', $entry);
        }

        return new self($provider, $ref, Payload::string($entry, 'title'));
    }
}
