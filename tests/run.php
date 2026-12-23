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

// Phone normalization, matching and serial masking (0.3.0).
assert(WarrantyRecord::normalizePhone('+84 912 345 678') === '0912345678');
assert(WarrantyRecord::normalizePhone('0084912345678') === '0912345678');
assert(WarrantyRecord::isValidPhone('0912 345 678'));
assert(!WarrantyRecord::isValidPhone('12345'));
$withPhone = new WarrantyRecord('SN-SECRET-9876', 'Example Phone', $period, '0912345678');
assert($withPhone->phoneMatches('+84912345678'));
assert(!$withPhone->phoneMatches('0987654321'));
assert(!(new WarrantyRecord('SN-1', 'No Phone', $period))->phoneMatches('0912345678'));
assert(WarrantyRecord::maskSerial('SN-SECRET-9876') === "\u{2022}\u{2022}\u{2022}\u{2022}9876");
assert(strpos(WarrantyRecord::maskSerial('SN-SECRET-9876'), 'SECRET') === false);

// Excel BOM, optional customer_phone column, in-file duplicates (0.3.0).
$bom = OpenWarrantyCsvImport::parse(
    "\xEF\xBB\xBFserial,product_name,purchased_on,warranty_months,customer_phone\n"
    . "SN-100,Example Laptop,2026-01-31,12,+84 912 345 678\n"
    . "sn-100,Duplicate Row,2026-02-01,12,0912345678\n"
    . "SN-101,Bad Phone,2026-02-01,12,123\n"
);
assert(count($bom['rows']) === 1);
assert($bom['rows'][0]['customer_phone'] === '0912345678');
assert(count($bom['errors']) === 2);

echo "All OpenWarranty tests passed.\n";
