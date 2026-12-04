<?php

namespace App\Integrations\Export;

use App\Models\User;
use App\Support\CsvWriter;

/**
 * A download that is one CSV table: a header and a row per entry, written as
 * the rows are read, through {@see CsvWriter}.
 */
abstract class CsvExport implements ExportFormat
{
    /**
     * @return list<string>
     */
    abstract protected function header(): array;

    /**
     * @return iterable<list<string|int|null>>
     */
    abstract protected function rows(User $user): iterable;

    public function extension(): string
    {
        return 'csv';
    }

    public function contentType(): string
    {
        return 'text/csv';
    }

    public function part(): string
    {
        return $this->code();
    }

    public function write(User $user, $out): void
    {
        CsvWriter::row($out, $this->header());

        foreach ($this->rows($user) as $row) {
            CsvWriter::row($out, $row);
        }
    }
}
