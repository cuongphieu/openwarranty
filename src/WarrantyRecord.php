<?php
declare(strict_types=1);

final class WarrantyRecord
{
    public function __construct(
        public readonly string $serial,
        public readonly string $productName,
        public readonly WarrantyPeriod $period,
    ) {
    }

    public static function normalizeSerial(string $serial): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim($serial)) ?? '');
    }

    public function normalizedSerial(): string
    {
        return self::normalizeSerial($this->serial);
    }
}
