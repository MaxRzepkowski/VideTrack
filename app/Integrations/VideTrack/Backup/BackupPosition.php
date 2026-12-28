<?php

namespace App\Integrations\VideTrack\Backup;

use App\Integrations\Import\Data\MediaSubject;
use App\Models\MediaItem;
use App\Support\Payload;

/**
 * The provider identity survives renumbering. The position still locates
 * the show on a fresh instance and is all earlier backups carry.
 */
final readonly class BackupPosition
{
    public function __construct(
        public string $type,
        public string $provider,
        public string $ref,
        public string $title,
        public ?string $sourceId = null,
    ) {}

    public static function of(MediaItem $item): self
    {
        return new self($item->type, $item->provider, $item->provider_ref, $item->title, $item->source_id);
    }

    /** @return array{string, string, string, string} */
    public function sheetColumns(): array
    {
        return [$this->type, $this->provider, $this->ref, $this->title];
    }

    /**
     * @return array{type: string, provider: string, ref: string, title: string, source_id?: string}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type, 'provider' => $this->provider, 'ref' => $this->ref, 'title' => $this->title,
            ...($this->sourceId === null ? [] : ['source_id' => $this->sourceId]),
        ];
    }

    /**
     * @param  array<mixed>  $entry
     */
    public static function fromArray(array $entry): self
    {
        $type = Payload::string($entry, 'type');
        $provider = Payload::string($entry, 'provider');
        $ref = Payload::string($entry, 'ref');

        if ($type === null || $provider === null || $ref === null) {
            throw InvalidBackupEntry::unidentified('import.skip_backup_no_position', $entry);
        }

        return new self($type, $provider, $ref, Payload::string($entry, 'title') ?? "{$type}:{$ref}", Payload::string($entry, 'source_id'));
    }

    public function subject(): MediaSubject
    {
        return MediaSubject::direct($this->type, $this->provider, $this->ref, $this->title, $this->sourceId);
    }
}
