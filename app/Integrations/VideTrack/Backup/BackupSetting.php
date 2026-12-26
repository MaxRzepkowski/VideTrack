<?php

namespace App\Integrations\VideTrack\Backup;

use App\Support\Payload;

/**
 * One setting the account chose, or one part of its profile, by the name it
 * is stored under. What the value may be is the account's rules to say when
 * it is restored, so a setting this version does not know is skipped by name.
 */
final readonly class BackupSetting implements BackupEntry
{
    public function __construct(
        public string $key,
        public mixed $value,
    ) {}

    public function toArray(): array
    {
        return ['key' => $this->key, 'value' => $this->value];
    }

    /**
     * @param  array<mixed>  $entry
     */
    public static function fromArray(array $entry): self
    {
        $key = Payload::string($entry, 'key');

        if ($key === null || ! array_key_exists('value', $entry)) {
            throw InvalidBackupEntry::because('import.skip_backup_setting_incomplete', $entry);
        }

        return new self($key, $entry['value']);
    }
}
