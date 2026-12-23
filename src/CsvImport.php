<?php
declare(strict_types=1);

/**
 * Parses warranty records from CSV text.
 *
 * Expected header (customer_phone is optional):
 * serial,product_name,purchased_on,warranty_months[,customer_phone]
 *
 * A UTF-8 BOM from Excel is accepted. Duplicate serials inside one file
 * are reported and skipped instead of silently overwriting earlier rows.
 */
final class OpenWarrantyCsvImport
{
    /**
     * @return array{rows: list<array{serial: string, product_name: string, purchased_on: string, warranty_months: int, customer_phone: string}>, errors: list<string>}
     */
    public static function parse(string $contents): array
    {
        $rows = [];
        $errors = [];
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return ['rows' => [], 'errors' => ['Không đọc được nội dung CSV.']];
        }

        fwrite($stream, $contents);
        rewind($stream);

        $header = fgetcsv($stream);
        if ($header === false) {
            fclose($stream);
            return ['rows' => [], 'errors' => ['File CSV trống.']];
        }

        $header = array_map(
            static fn ($value): string => strtolower(trim((string) $value)),
            $header
        );
        $expected = ['serial', 'product_name', 'purchased_on', 'warranty_months'];
        $expectedWithPhone = [...$expected, 'customer_phone'];
        if ($header !== $expected && $header !== $expectedWithPhone) {
            fclose($stream);
            return [
                'rows' => [],
                'errors' => ['Dòng tiêu đề CSV phải là: ' . implode(',', $expected)
                    . ' (có thể thêm ,customer_phone ở cuối)'],
            ];
        }
        $columnCount = count($header);
        $seenSerials = [];

        $line = 1;
        while (($data = fgetcsv($stream)) !== false) {
            $line++;
            if ($data === [null] || $data === ['']) {
                continue;
            }
            if (count($data) !== $columnCount) {
                $errors[] = "Dòng {$line}: cần {$columnCount} cột.";
                continue;
            }

            $values = array_map(
                static fn ($value): string => trim((string) $value),
                $data
            );
            [$serial, $productName, $purchasedOn, $warrantyMonths] = $values;
            $customerPhone = $values[4] ?? '';

            if ($serial === '' || $productName === '') {
                $errors[] = "Dòng {$line}: serial và product_name là bắt buộc.";
                continue;
            }

            $date = DateTimeImmutable::createFromFormat('Y-m-d', $purchasedOn);
            if ($date === false || $date->format('Y-m-d') !== $purchasedOn) {
                $errors[] = "Dòng {$line}: purchased_on phải theo dạng YYYY-MM-DD.";
                continue;
            }

            if (!ctype_digit($warrantyMonths) || (int) $warrantyMonths > 240) {
                $errors[] = "Dòng {$line}: warranty_months phải là số nguyên từ 0 đến 240.";
                continue;
            }

            $normalizedPhone = '';
            if ($customerPhone !== '') {
                $digits = preg_replace('/\D+/', '', $customerPhone) ?? '';
                if (str_starts_with($digits, '0084')) {
                    $digits = '0' . substr($digits, 4);
                } elseif (str_starts_with($digits, '84') && strlen($digits) === 11) {
                    $digits = '0' . substr($digits, 2);
                }
                if (preg_match('/^0\d{9}$/', $digits) !== 1) {
                    $errors[] = "Dòng {$line}: customer_phone không đúng định dạng số điện thoại Việt Nam.";
                    continue;
                }
                $normalizedPhone = $digits;
            }

            $normalizedSerial = strtoupper(preg_replace('/\s+/', '', $serial) ?? '');
            if (isset($seenSerials[$normalizedSerial])) {
                $errors[] = "Dòng {$line}: serial {$serial} bị trùng trong file (đã có ở dòng {$seenSerials[$normalizedSerial]}), bỏ qua dòng này.";
                continue;
            }
            $seenSerials[$normalizedSerial] = $line;

            $rows[] = [
                'serial' => $serial,
                'product_name' => $productName,
                'purchased_on' => $purchasedOn,
                'warranty_months' => (int) $warrantyMonths,
                'customer_phone' => $normalizedPhone,
            ];
        }

        fclose($stream);
        return ['rows' => $rows, 'errors' => $errors];
    }
}
