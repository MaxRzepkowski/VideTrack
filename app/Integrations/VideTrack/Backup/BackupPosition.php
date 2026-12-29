<?php

namespace App\Integrations\VideTrack\Backup;

use App\Integrations\Import\Data\MediaSubject;
use App\Models\MediaItem;
use App\Support\Payload;

/**
 * The provider identity survives renumbering. The position still locates
 * the show on a fresh instance and is all earlier backups carry.
 */
final readonly class BackupPosition implements BackupEntry
{
    public function __construct(
        public string $type,
        public string $provider,
        public string $ref,
        public ?string $title = null,
        public ?string $sourceId = null,
    ) {}

    public static function of(MediaItem $item): self
    {
        return new self($item->type, $item->provider, $item->provider_ref, $item->title, $item->source_id);
    }

    /** @return array{string, string, string, ?string} */
    public function sheetColumns(): array
    {
        return [$this->type, $this->provider, $this->ref, $this->title];
    }

    /**
     * @return array{type: string, provider: string, ref: string, title?: string, source_id?: string}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type, 'provider' => $this->provider, 'ref' => $this->ref,
            ...($this->title === null ? [] : ['title' => $this->title]),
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
        $sourceId = Payload::string($entry, 'source_id');

        if ($type === null || $provider === null || $ref === null) {
            throw InvalidBackupEntry::unidentified('import.skip_backup_no_position', $entry);
        }

        if ($type === 'issue' && array_key_exists('source_id', $entry) && $sourceId === null) {
            throw InvalidBackupEntry::unidentified('import.skip_backup_issue_refs', $entry);
        }

        return new self($type, $provider, $ref, Payload::string($entry, 'title'), $sourceId);
    }

    public function subject(): MediaSubject
    {
        return MediaSubject::direct($this->type, $this->provider, $this->ref, $this->title ?? "{$this->type}:{$this->ref}", $this->sourceId);
    }
}
