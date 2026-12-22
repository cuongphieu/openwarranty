<?php
declare(strict_types=1);

final class WarrantyLookup
{
    /** @var array<string, WarrantyRecord> */
    private array $records = [];

    public function register(WarrantyRecord $record): void
    {
        $this->records[$record->normalizedSerial()] = $record;
    }

    public function findBySerial(string $serial): ?WarrantyRecord
    {
        return $this->records[WarrantyRecord::normalizeSerial($serial)] ?? null;
    }
}
