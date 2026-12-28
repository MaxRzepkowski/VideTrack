<?php

namespace App\Integrations\Import\Data;

use App\Integrations\Import\ImportInputKind;
use App\Models\ServiceConnection;
use App\Support\Payload;
use Illuminate\Support\Facades\Crypt;
use LogicException;

/**
 * What a run reads from. It travels in the job payload, so credentials are
 * sealed: a username is harmless, but the same slot carries keys too, and
 * the queue table is not the place for them in clear.
 */
final readonly class ImportInput
{
    private function __construct(
        public ImportInputKind $kind,
        private ?string $path = null,
        private ?string $sealedCredentials = null,
        public ?int $connectionId = null,
        public ?string $fileName = null,
        private ?string $connectionVersion = null,
    ) {}

    /**
     * An uploaded export at an absolute path; the run deletes it when done.
     * $fileName is what the user's file was called, for an export whose name
     * is all that names what it holds (a list saved as its own file).
     */
    public static function file(string $path, ?string $fileName = null): self
    {
        return new self(ImportInputKind::File, path: $path, fileName: $fileName);
    }

    /**
     * @param  array<string, string>  $values
     */
    public static function credentials(array $values): self
    {
        return new self(
            ImportInputKind::Credentials,
            sealedCredentials: Crypt::encryptString(json_encode($values, JSON_THROW_ON_ERROR)),
        );
    }

    public static function connection(ServiceConnection $connection): self
    {
        return new self(ImportInputKind::Connection, connectionId: $connection->id, connectionVersion: $connection->importVersion());
    }

    /** A job queued without a version cannot identify its original account. */
    public function matches(?ServiceConnection $connection): bool
    {
        return $connection !== null && ($this->connectionVersion ?? null) === $connection->importVersion();
    }

    /** Where the uploaded export lies; only an input made from a file has one. */
    public function filePath(): string
    {
        return $this->path ?? throw new LogicException('An import input that is not a file was read as one.');
    }

    /**
     * What the user typed into a field of the source's form, blank when they
     * left it blank; a field the form does not have is a mistake in the source.
     */
    public function credential(string $key): string
    {
        $values = $this->sealedCredentials === null ? [] : Payload::stringMap(json_decode(Crypt::decryptString($this->sealedCredentials), true));

        return $values[$key] ?? throw new LogicException("An import input without the credential [{$key}].");
    }
}
