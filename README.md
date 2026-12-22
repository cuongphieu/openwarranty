# OpenWarranty

Open-source serial and warranty tracking for electronics retailers, maintained by Minh Quân (minhquan.net).

Computer and electronics shops sell products identified by serial number or IMEI, and customers later need to check whether a device is still under warranty, when coverage expires, and what to do next. OpenWarranty is a WooCommerce plugin plus a small, dependency-free PHP core for that workflow, extracted from real retail operations: registering a serial at sale time, calculating the warranty expiry date, looking a device up by serial, and reporting active or expired coverage.

## WooCommerce plugin

Version 0.2.0 adds a WordPress/WooCommerce plugin (`openwarranty.php`):

- Admin screen (**OpenWarranty** in wp-admin) to add warranty records by serial/IMEI, product name, purchase date, and warranty months
- CSV import of serials from POS and supplier files, with per-line error reporting
- Public warranty lookup shortcode: `[openwarranty_lookup]`
- A "Warranty lookup" tab on WooCommerce product pages
- Automatic registration when a WooCommerce order completes and an order item carries a `serial_number` (or `_serial_number`) item meta value; warranty length comes from the product `_warranty_months` meta, defaulting to 12 months
- Lookup rate limiting and nonce/capability checks on every form

### Install

1. Download this repository as a ZIP from GitHub (Code → Download ZIP).
2. In wp-admin, go to Plugins → Add New → Upload Plugin and upload the ZIP. Make sure the extracted folder is named `openwarranty`.
3. Activate **OpenWarranty for WooCommerce** (WooCommerce must be active).
4. Add records under **OpenWarranty**, or import a CSV file.
5. Put `[openwarranty_lookup]` on a page such as `/tra-cuu-bao-hanh/` so customers can check coverage by serial.

### CSV format

```csv
serial,product_name,purchased_on,warranty_months
SN-001,Example Laptop,2026-01-31,12
SN-002,Example Printer,2026-02-15,24
```

Dates use `YYYY-MM-DD`. Importing an existing serial updates its record.

## PHP core

- Warranty period calculation with month-end clamping (for example, 31 January + 1 month expires on 28 February)
- Active/expired status and days remaining
- Serial normalization and lookup by serial number
- CSV parsing with header and per-line validation
- Dependency-free PHP 8.1+ code with a runnable test script

## Roadmap

- Repair intake and return status tracking
- Expiry alerts for shops and customers
- Vietnamese and English interfaces
- Warranty lookup by phone number with customer verification

## Run the tests

```bash
php tests/run.php
```

## License

MIT
