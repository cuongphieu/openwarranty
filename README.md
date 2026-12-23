# OpenWarranty

Open-source serial and warranty tracking for electronics retailers, maintained by Minh Quân (minhquan.net).

Computer and electronics shops sell products identified by serial number or IMEI, and customers later need to check whether a device is still under warranty, when coverage expires, and what to do next. OpenWarranty is a WooCommerce plugin plus a small, dependency-free PHP core for that workflow, extracted from real retail operations: registering a serial at sale time, calculating the warranty expiry date, looking a device up by serial, and reporting active or expired coverage.

## WooCommerce plugin

Version 0.3.0 is a WordPress/WooCommerce plugin (`openwarranty.php`) with a Vietnamese-first interface:

- Admin screen (**OpenWarranty** in wp-admin) to add warranty records by serial/IMEI, product name, purchase date, warranty months, and the customer's phone number
- CSV import of serials from POS and supplier files, with per-line error reporting; Excel UTF-8 BOM is accepted, an optional `customer_phone` column is supported, and duplicate serials are reported and skipped instead of silently overwriting existing records
- Public warranty lookup shortcode: `[openwarranty_lookup]` — customers must enter both the serial/IMEI **and** the phone number used at purchase; the result only shows a masked serial (last four characters), and an unknown serial, a wrong phone, and a record without a phone all return the same message so the form cannot probe which serials exist
- Responsive lookup form styling for mobile, tablet, and desktop; the plugin does not add tabs or anything else to product pages
- Automatic registration when a WooCommerce order completes and an order item carries a `serial_number` (or `_serial_number`) item meta value, using the order's billing phone; warranty length comes from the product `_warranty_months` meta, defaulting to 12 months
- Lookup rate limiting and nonce/capability checks on every form
- Updating from 0.2.0 adds the `customer_phone` column in place via `dbDelta`; existing records keep working in admin, but public lookup needs a phone number on the record

### Install

1. Download this repository as a ZIP from GitHub (Code → Download ZIP).
2. In wp-admin, go to Plugins → Add New → Upload Plugin and upload the ZIP. Make sure the extracted folder is named `openwarranty`.
3. Activate **OpenWarranty for WooCommerce** (WooCommerce must be active).
4. Add records under **OpenWarranty**, or import a CSV file.
5. Put `[openwarranty_lookup]` on a page such as `/tra-cuu-bao-hanh/` so customers can check coverage by serial and phone number.

### CSV format

```csv
serial,product_name,purchased_on,warranty_months,customer_phone
SN-001,Example Laptop,2026-01-31,12,0912345678
SN-002,Example Printer,2026-02-15,24,0987654321
```

Dates use `YYYY-MM-DD`. The `customer_phone` column is optional (the four-column header still works), Vietnamese numbers in `+84` form are normalized, and importing a serial that already exists reports an error for that line instead of overwriting the record.

## PHP core

- Warranty period calculation with month-end clamping (for example, 31 January + 1 month expires on 28 February)
- Active/expired status and days remaining
- Serial normalization and lookup by serial number
- CSV parsing with header and per-line validation
- Dependency-free PHP 8.1+ code with a runnable test script

## Roadmap

- Repair intake and return status tracking
- Expiry alerts for shops and customers
- English interface alongside the Vietnamese one

## Run the tests

```bash
php tests/run.php
```

## License

MIT
