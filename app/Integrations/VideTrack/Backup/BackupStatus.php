<?php

namespace App\Integrations\VideTrack\Backup;

use App\Enums\MediaUserStatus;
use App\Support\Payload;
use Carbon\CarbonImmutable;

/**
 * An open attempt — on hold or in progress — with its counter (pages,
 * chapters, minutes) and when it began and last changed.
 */
final readonly class BackupStatus implements BackupEntry
{
    public function __construct(
        public BackupPosition $position,
        public MediaUserStatus $status,
        public ?CarbonImmutable $setAt,
        public ?int $progress,
        public ?CarbonImmutable $updatedAt = null,
    ) {}

    public function toArray(): array
    {
        return [
            ...$this->position->toArray(),
            'status' => $this->status->value,
            'set_at' => $this->setAt?->toIso8601String(),
            'progress' => $this->progress,
            ...($this->updatedAt === null ? [] : ['updated_at' => $this->updatedAt->toIso8601String()]),
        ];
    }

    /**
     * @param  array<mixed>  $entry
     */
    public static function fromArray(array $entry): self
    {
        $progress = Payload::int($entry, 'progress');

        return new self(
            BackupPosition::fromArray($entry),
            Payload::enum($entry, 'status', MediaUserStatus::class)
                ?? throw InvalidBackupEntry::because('import.skip_backup_unknown_status', $entry),
            Payload::instant($entry['set_at'] ?? null),
            $progress !== null && $progress >= 0 ? $progress : null,
            Payload::instant($entry['updated_at'] ?? null),
        );
    }
}
