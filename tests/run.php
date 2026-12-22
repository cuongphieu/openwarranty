<?php
declare(strict_types=1);

require __DIR__ . '/../src/WarrantyPeriod.php';
require __DIR__ . '/../src/WarrantyRecord.php';
require __DIR__ . '/../src/WarrantyLookup.php';

$period = new WarrantyPeriod(new DateTimeImmutable('2026-01-31'), 1);
assert($period->expiresOn()->format('Y-m-d') === '2026-02-28');
assert($period->isActive(new DateTimeImmutable('2026-02-28')));
assert(!$period->isActive(new DateTimeImmutable('2026-03-01')));
assert($period->daysRemaining(new DateTimeImmutable('2026-02-01')) === 27);

$lookup = new WarrantyLookup();
$lookup->register(new WarrantyRecord('SN 123-ABC', 'Example Laptop', $period));
assert($lookup->findBySerial('sn123-abc')?->productName === 'Example Laptop');
assert($lookup->findBySerial('missing') === null);

echo "All OpenWarranty tests passed.\n";
