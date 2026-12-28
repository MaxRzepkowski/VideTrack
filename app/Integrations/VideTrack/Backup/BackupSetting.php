<?php

namespace App\Integrations\VideTrack\Backup;

use App\Accounts\Preferences\UserPreferences;
use App\Support\Payload;

/**
 * One setting the account chose, or one part of its profile, by the name it
 * is stored under. What the value may be is the account's rules to say when
 * it is restored, so a setting this version does not know is skipped by name.
 */
final readonly class BackupSetting implements BackupEntry
{
    private const BY_PART = [UserPreferences::TYPE_SOURCES, UserPreferences::MATURE_CONTENT];

    public function __construct(
        public string $key,
        public mixed $value,
    ) {}

    public function toArray(): array
    {
        return ['key' => $this->key, 'value' => $this->value];
    }

    /**
     * Each type or provider is an independent choice. Analysis and import
     * count the same parts, including one row for a malformed setting.
     *
     * @param  array<mixed>  $entry
     * @return non-empty-list<array<mixed>>
     */
    public static function parts(array $entry): array
    {
        $key = Payload::string($entry, 'key');
        $value = $entry['value'] ?? null;

        if (! in_array($key, self::BY_PART, true) || ! is_array($value) || $value === []) {
            return [$entry];
        }

        $parts = [];
        foreach ($value as $name => $choice) {
            $parts[] = ['key' => $key, 'value' => [$name => $choice]];
        }

        return $parts;
    }

    /** Name the rejected part without including its value in the report. */
    public function label(): string
    {
        if (in_array($this->key, self::BY_PART, true) && is_array($this->value) && $this->value !== []) {
            return $this->key.'.'.array_key_first($this->value);
        }

        return $this->key;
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
