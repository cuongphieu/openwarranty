<?php
declare(strict_types=1);

final class WarrantyRecord
{
    public function __construct(
        public readonly string $serial,
        public readonly string $productName,
        public readonly WarrantyPeriod $period,
        public readonly string $customerPhone = '',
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

    /** Normalizes a Vietnamese phone number to the 0xxxxxxxxx form. */
    public static function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', trim($phone)) ?? '';
        if (str_starts_with($digits, '0084')) {
            $digits = '0' . substr($digits, 4);
        } elseif (str_starts_with($digits, '84') && strlen($digits) === 11) {
            $digits = '0' . substr($digits, 2);
        }
        return $digits;
    }

    public static function isValidPhone(string $phone): bool
    {
        return preg_match('/^0\d{9}$/', self::normalizePhone($phone)) === 1;
    }

    public function phoneMatches(string $phone): bool
    {
        $stored = self::normalizePhone($this->customerPhone);
        return $stored !== '' && hash_equals($stored, self::normalizePhone($phone));
    }

    /** Masks all but the last four characters, e.g. \u2022\u2022\u2022\u2022-1234 style output. */
    public static function maskSerial(string $serial): string
    {
        $serial = trim($serial);
        $length = strlen($serial);
        if ($length <= 4) {
            return str_repeat("\u{2022}", max(1, $length));
        }
        return str_repeat("\u{2022}", 4) . substr($serial, -4);
    }
}
