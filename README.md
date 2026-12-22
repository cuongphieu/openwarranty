# OpenWarranty

Open-source serial and warranty tracking for electronics retailers, maintained by Minh Quân (minhquan.net).

Computer and electronics shops sell products identified by serial number or IMEI, and customers later need to check whether a device is still under warranty, when coverage expires, and what to do next. OpenWarranty is a small, dependency-free PHP core for that workflow, extracted from real retail operations: registering a serial at sale time, calculating the warranty expiry date, looking a device up by serial, and reporting active or expired coverage.

## Current core

- Warranty period calculation with month-end clamping (for example, 31 January + 1 month expires on 28 February)
- Active/expired status and days remaining
- Serial normalization and lookup by serial number
- Dependency-free PHP 8.1+ code with a runnable test script

## Roadmap

- WordPress/WooCommerce plugin with a public warranty lookup page
- CSV import of serials from POS and supplier files
- Repair intake and return status tracking
- Expiry alerts for shops and customers
- Vietnamese and English interfaces

## Run the tests

php tests/run.php

## License

MIT
