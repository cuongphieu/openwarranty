<?php
declare(strict_types=1);

/**
 * Parses warranty records from CSV text.
 *
 * Expected header:
 * serial,product_name,purchased_on,warranty_months
 */
final class OpenWarrantyCsvImport
{
    /**
     * @return array{rows: list<array{serial: string, product_name: string, purchased_on: string, warranty_months: int}>, errors: list<string>}
     */
    public static function parse(string $contents): array
    {
        $rows = [];
        $errors = [];
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return ['rows' => [], 'errors' => ['Could not read the CSV contents.']];
        }

        fwrite($stream, $contents);
        rewind($stream);

        $header = fgetcsv($stream);
        if ($header === false) {
            fclose($stream);
            return ['rows' => [], 'errors' => ['The CSV file is empty.']];
        }

        $header = array_map(
            static fn ($value): string => strtolower(trim((string) $value)),
            $header
        );
        $expected = ['serial', 'product_name', 'purchased_on', 'warranty_months'];
        if ($header !== $expected) {
            fclose($stream);
            return [
                'rows' => [],
                'errors' => ['CSV header must be exactly: ' . implode(',', $expected)],
            ];
        }

        $line = 1;
        while (($data = fgetcsv($stream)) !== false) {
            $line++;
            if ($data === [null] || $data === ['']) {
                continue;
            }
            if (count($data) !== 4) {
                $errors[] = "Line {$line}: expected 4 columns.";
                continue;
            }

            [$serial, $productName, $purchasedOn, $warrantyMonths] = array_map(
                static fn ($value): string => trim((string) $value),
                $data
            );

            if ($serial === '' || $productName === '') {
                $errors[] = "Line {$line}: serial and product_name are required.";
                continue;
            }

            $date = DateTimeImmutable::createFromFormat('Y-m-d', $purchasedOn);
            if ($date === false || $date->format('Y-m-d') !== $purchasedOn) {
                $errors[] = "Line {$line}: purchased_on must use YYYY-MM-DD.";
                continue;
            }

            if (!ctype_digit($warrantyMonths) || (int) $warrantyMonths > 240) {
                $errors[] = "Line {$line}: warranty_months must be a whole number from 0 to 240.";
                continue;
            }

            $rows[] = [
                'serial' => $serial,
                'product_name' => $productName,
                'purchased_on' => $purchasedOn,
                'warranty_months' => (int) $warrantyMonths,
            ];
        }

        fclose($stream);
        return ['rows' => $rows, 'errors' => $errors];
    }
}
