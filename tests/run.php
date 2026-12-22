<?php
declare(strict_types=1);

require __DIR__ . '/../src/WarrantyPeriod.php';
require __DIR__ . '/../src/WarrantyRecord.php';
require __DIR__ . '/../src/WarrantyLookup.php';
require __DIR__ . '/../src/CsvImport.php';

$period = new WarrantyPeriod(new DateTimeImmutable('2026-01-31'), 1);
assert($period->expiresOn()->format('Y-m-d') === '2026-02-28');
assert($period->isActive(new DateTimeImmutable('2026-02-28')));
assert(!$period->isActive(new DateTimeImmutable('2026-03-01')));
assert($period->daysRemaining(new DateTimeImmutable('2026-02-01')) === 27);

$lookup = new WarrantyLookup();
$lookup->register(new WarrantyRecord('SN 123-ABC', 'Example Laptop', $period));
assert($lookup->findBySerial('sn123-abc')?->productName === 'Example Laptop');
assert($lookup->findBySerial('missing') === null);

$csv = OpenWarrantyCsvImport::parse(
    "serial,product_name,purchased_on,warranty_months\n"
    . "SN-001,Example Laptop,2026-01-31,12\n"
    . "SN-002,Broken Row,31/01/2026,12\n"
);
assert(count($csv['rows']) === 1);
assert($csv['rows'][0]['serial'] === 'SN-001');
assert($csv['rows'][0]['warranty_months'] === 12);
assert(count($csv['errors']) === 1);

$badHeader = OpenWarrantyCsvImport::parse("serial,product\nSN-001,Laptop\n");
assert($badHeader['rows'] === []);
assert(count($badHeader['errors']) === 1);

echo "All OpenWarranty tests passed.\n";
