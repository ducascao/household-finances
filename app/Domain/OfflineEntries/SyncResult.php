<?php

namespace App\Domain\OfflineEntries;

final readonly class SyncResult
{
    /**
     * @param  list<array{row: OfflineEntryRow, error: string}>  $errors
     */
    public function __construct(
        public int $imported,
        public int $duplicates,
        public array $errors,
    ) {}
}
