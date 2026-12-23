<?php
/**
 * Plugin Name:       OpenWarranty for WooCommerce
 * Plugin URI:        https://github.com/cuongphieu/openwarranty
 * Description:       Quản lý serial và bảo hành cho cửa hàng điện tử trên WooCommerce: tra cứu bảo hành đối chiếu số điện thoại, che serial, nhập CSV.
 * Version:           0.3.0
 * Author:            Minh Quân
 * Author URI:        https://minhquan.net
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       openwarranty
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/src/WarrantyPeriod.php';
require_once __DIR__ . '/src/WarrantyRecord.php';
require_once __DIR__ . '/src/WarrantyLookup.php';
require_once __DIR__ . '/src/CsvImport.php';

const OPENWARRANTY_VERSION = '0.3.0';

function openwarranty_table_name(): string
{
    global $wpdb;
    return $wpdb->prefix . 'openwarranty_records';
}

function openwarranty_activate(): void
{
    global $wpdb;

    $table = openwarranty_table_name();
    $charsetCollate = $wpdb->get_charset_collate();
    $sql = "CREATE TABLE {$table} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        serial varchar(191) NOT NULL,
        serial_normalized varchar(191) NOT NULL,
        product_name varchar(255) NOT NULL,
        purchased_on date NOT NULL,
        warranty_months int(11) unsigned NOT NULL DEFAULT 12,
        customer_phone varchar(20) NOT NULL DEFAULT '',
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY serial_normalized (serial_normalized)
    ) {$charsetCollate};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
    update_option('openwarranty_version', OPENWARRANTY_VERSION);
}
register_activation_hook(__FILE__, 'openwarranty_activate');

/** Runs dbDelta again after an update so new columns are added in place. */
function openwarranty_maybe_upgrade(): void
{
    if (get_option('openwarranty_version') !== OPENWARRANTY_VERSION) {
        openwarranty_activate();
    }
}
add_action('plugins_loaded', 'openwarranty_maybe_upgrade');

function openwarranty_can_manage(): bool
{
    return current_user_can('manage_woocommerce') || current_user_can('manage_options');
}

/**
 * Creates or updates one warranty record, keyed by normalized serial.
 *
 * @return true|WP_Error
 */
function openwarranty_save_record(
    string $serial,
    string $productName,
    string $purchasedOn,
    int $warrantyMonths,
    string $customerPhone = '',
    bool $allowUpdate = false
) {
    global $wpdb;

    $serial = trim($serial);
    $productName = trim($productName);
    $date = DateTimeImmutable::createFromFormat('Y-m-d', $purchasedOn);

    if ($serial === '' || $productName === '') {
        return new WP_Error('openwarranty_required', __('Serial và tên sản phẩm là bắt buộc.', 'openwarranty'));
    }
    if ($date === false || $date->format('Y-m-d') !== $purchasedOn) {
        return new WP_Error('openwarranty_date', __('Ngày mua phải theo dạng YYYY-MM-DD.', 'openwarranty'));
    }
    if ($warrantyMonths < 0 || $warrantyMonths > 240) {
        return new WP_Error('openwarranty_months', __('Thời hạn bảo hành phải từ 0 đến 240 tháng.', 'openwarranty'));
    }
    $customerPhone = trim($customerPhone);
    if ($customerPhone !== '' && !WarrantyRecord::isValidPhone($customerPhone)) {
        return new WP_Error('openwarranty_phone', __('Số điện thoại khách hàng không đúng định dạng Việt Nam.', 'openwarranty'));
    }
    $customerPhone = $customerPhone === '' ? '' : WarrantyRecord::normalizePhone($customerPhone);

    if (!$allowUpdate && openwarranty_find_record($serial) !== null) {
        return new WP_Error(
            'openwarranty_duplicate',
            sprintf(
                /* translators: %s: serial number. */
                __('Serial %s đã có hồ sơ bảo hành, không ghi đè. Kiểm tra lại trước khi sửa.', 'openwarranty'),
                $serial
            )
        );
    }

    $now = current_time('mysql');
    $table = openwarranty_table_name();
    $result = $wpdb->query(
        $wpdb->prepare(
            "INSERT INTO {$table}
                (serial, serial_normalized, product_name, purchased_on, warranty_months, customer_phone, created_at, updated_at)
             VALUES (%s, %s, %s, %s, %d, %s, %s, %s)
             ON DUPLICATE KEY UPDATE
                serial = VALUES(serial),
                product_name = VALUES(product_name),
                purchased_on = VALUES(purchased_on),
                warranty_months = VALUES(warranty_months),
                customer_phone = VALUES(customer_phone),
                updated_at = VALUES(updated_at)",
            $serial,
            WarrantyRecord::normalizeSerial($serial),
            $productName,
            $purchasedOn,
            $warrantyMonths,
            $customerPhone,
            $now,
            $now
        )
    );

    if ($result === false) {
        return new WP_Error('openwarranty_db', __('Không lưu được hồ sơ bảo hành.', 'openwarranty'));
    }

    return true;
}

function openwarranty_find_record(string $serial): ?object
{
    global $wpdb;

    $table = openwarranty_table_name();
    $record = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT * FROM {$table} WHERE serial_normalized = %s LIMIT 1",
            WarrantyRecord::normalizeSerial($serial)
        )
    );

    return $record ?: null;
}

/** @return list<object> */
function openwarranty_recent_records(int $limit = 50): array
{
    global $wpdb;

    $table = openwarranty_table_name();
    $records = $wpdb->get_results(
        $wpdb->prepare("SELECT * FROM {$table} ORDER BY updated_at DESC LIMIT %d", max(1, min(200, $limit)))
    );

    return is_array($records) ? $records : [];
}

function openwarranty_record_period(object $record): WarrantyPeriod
{
    return new WarrantyPeriod(
        new DateTimeImmutable((string) $record->purchased_on),
        (int) $record->warranty_months
    );
}

/**
 * When a WooCommerce order completes, register warranty records for order
 * items that carry a serial_number (or _serial_number) item meta value.
 * Warranty length comes from the product _warranty_months meta, default 12.
 */
function openwarranty_register_order_serials(int $orderId): void
{
    if (!function_exists('wc_get_order')) {
        return;
    }

    $order = wc_get_order($orderId);
    if (!$order) {
        return;
    }

    $purchasedOn = $order->get_date_completed() ?: $order->get_date_created();
    $purchasedOn = $purchasedOn ? $purchasedOn->date('Y-m-d') : current_time('Y-m-d');

    foreach ($order->get_items() as $item) {
        $serial = (string) ($item->get_meta('serial_number') ?: $item->get_meta('_serial_number'));
        if (trim($serial) === '') {
            continue;
        }

        $product = $item->get_product();
        $months = $product ? (int) $product->get_meta('_warranty_months') : 0;
        if ($months <= 0) {
            $months = (int) apply_filters('openwarranty_default_months', 12, $item, $order);
        }

        openwarranty_save_record($serial, $item->get_name(), $purchasedOn, $months, (string) $order->get_billing_phone(), true);
    }
}
add_action('woocommerce_order_status_completed', 'openwarranty_register_order_serials');

function openwarranty_admin_menu(): void
{
    add_menu_page(
        __('OpenWarranty', 'openwarranty'),
        __('OpenWarranty', 'openwarranty'),
        'manage_woocommerce',
        'openwarranty',
        'openwarranty_admin_page',
        'dashicons-shield-alt',
        56
    );
}
add_action('admin_menu', 'openwarranty_admin_menu');

/** @return list<string> Notices produced while handling an admin submission. */
function openwarranty_handle_admin_submission(): array
{
    if (!isset($_POST['openwarranty_action'])) {
        return [];
    }

    if (!openwarranty_can_manage()) {
        return [__('Bạn không có quyền quản lý hồ sơ bảo hành.', 'openwarranty')];
    }
    check_admin_referer('openwarranty_admin');

    $action = sanitize_key(wp_unslash($_POST['openwarranty_action']));

    if ($action === 'add') {
        $result = openwarranty_save_record(
            sanitize_text_field(wp_unslash($_POST['serial'] ?? '')),
            sanitize_text_field(wp_unslash($_POST['product_name'] ?? '')),
            sanitize_text_field(wp_unslash($_POST['purchased_on'] ?? '')),
            absint($_POST['warranty_months'] ?? 12),
            sanitize_text_field(wp_unslash($_POST['customer_phone'] ?? ''))
        );
        return is_wp_error($result)
            ? [$result->get_error_message()]
            : [__('Đã lưu hồ sơ bảo hành.', 'openwarranty')];
    }

    if ($action === 'import') {
        if (empty($_FILES['openwarranty_csv']['tmp_name']) || !is_uploaded_file($_FILES['openwarranty_csv']['tmp_name'])) {
            return [__('Hãy chọn file CSV để nhập.', 'openwarranty')];
        }
        if ((int) ($_FILES['openwarranty_csv']['size'] ?? 0) > 2 * MB_IN_BYTES) {
            return [__('File CSV lớn hơn 2 MB.', 'openwarranty')];
        }

        $contents = file_get_contents($_FILES['openwarranty_csv']['tmp_name']);
        if ($contents === false) {
            return [__('Không đọc được file CSV.', 'openwarranty')];
        }

        $parsed = OpenWarrantyCsvImport::parse($contents);
        $saved = 0;
        foreach ($parsed['rows'] as $row) {
            $result = openwarranty_save_record(
                $row['serial'],
                $row['product_name'],
                $row['purchased_on'],
                $row['warranty_months'],
                $row['customer_phone'] ?? ''
            );
            if ($result === true) {
                $saved++;
            } else {
                $parsed['errors'][] = $row['serial'] . ': ' . $result->get_error_message();
            }
        }

        return array_merge(
            [sprintf(
                /* translators: %d: number of imported records. */
                __('Đã nhập %d hồ sơ bảo hành.', 'openwarranty'),
                $saved
            )],
            $parsed['errors']
        );
    }

    return [];
}

function openwarranty_admin_page(): void
{
    if (!openwarranty_can_manage()) {
        wp_die(esc_html__('Bạn không có quyền quản lý hồ sơ bảo hành.', 'openwarranty'));
    }

    $notices = openwarranty_handle_admin_submission();
    $records = openwarranty_recent_records();
    ?>
    <div class="wrap">
        <h1><?php echo esc_html__('OpenWarranty', 'openwarranty'); ?></h1>

        <?php foreach ($notices as $notice) : ?>
            <div class="notice notice-info is-dismissible"><p><?php echo esc_html($notice); ?></p></div>
        <?php endforeach; ?>

        <h2><?php echo esc_html__('Thêm hồ sơ bảo hành', 'openwarranty'); ?></h2>
        <form method="post">
            <?php wp_nonce_field('openwarranty_admin'); ?>
            <input type="hidden" name="openwarranty_action" value="add">
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="ow-serial"><?php echo esc_html__('Serial / IMEI', 'openwarranty'); ?></label></th>
                    <td><input id="ow-serial" name="serial" type="text" class="regular-text" required></td>
                </tr>
                <tr>
                    <th scope="row"><label for="ow-product"><?php echo esc_html__('Tên sản phẩm', 'openwarranty'); ?></label></th>
                    <td><input id="ow-product" name="product_name" type="text" class="regular-text" required></td>
                </tr>
                <tr>
                    <th scope="row"><label for="ow-purchased"><?php echo esc_html__('Ngày mua', 'openwarranty'); ?></label></th>
                    <td><input id="ow-purchased" name="purchased_on" type="date" required></td>
                </tr>
                <tr>
                    <th scope="row"><label for="ow-phone"><?php echo esc_html__('Số điện thoại khách hàng', 'openwarranty'); ?></label></th>
                    <td><input id="ow-phone" name="customer_phone" type="tel" class="regular-text" placeholder="09xxxxxxxx">
                    <p class="description"><?php echo esc_html__('Khách dùng số này để đối chiếu khi tra cứu bảo hành. Nên nhập đủ.', 'openwarranty'); ?></p></td>
                </tr>
                <tr>
                    <th scope="row"><label for="ow-months"><?php echo esc_html__('Bảo hành (tháng)', 'openwarranty'); ?></label></th>
                    <td><input id="ow-months" name="warranty_months" type="number" min="0" max="240" value="12" required></td>
                </tr>
            </table>
            <?php submit_button(__('Lưu hồ sơ', 'openwarranty')); ?>
        </form>

        <h2><?php echo esc_html__('Nhập CSV', 'openwarranty'); ?></h2>
        <p><code>serial,product_name,purchased_on,warranty_months,customer_phone</code> (cột customer_phone có thể bỏ trống; file CSV từ Excel có BOM vẫn nhập được; serial trùng sẽ báo lỗi, không ghi đè)</p>
        <form method="post" enctype="multipart/form-data">
            <?php wp_nonce_field('openwarranty_admin'); ?>
            <input type="hidden" name="openwarranty_action" value="import">
            <input type="file" name="openwarranty_csv" accept=".csv,text/csv" required>
            <?php submit_button(__('Nhập hồ sơ', 'openwarranty'), 'secondary', 'submit', false); ?>
        </form>

        <h2><?php echo esc_html__('Hồ sơ gần đây', 'openwarranty'); ?></h2>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th><?php echo esc_html__('Serial', 'openwarranty'); ?></th>
                    <th><?php echo esc_html__('Sản phẩm', 'openwarranty'); ?></th>
                    <th><?php echo esc_html__('Số điện thoại', 'openwarranty'); ?></th>
                    <th><?php echo esc_html__('Ngày mua', 'openwarranty'); ?></th>
                    <th><?php echo esc_html__('Hết hạn', 'openwarranty'); ?></th>
                    <th><?php echo esc_html__('Trạng thái', 'openwarranty'); ?></th>
                </tr>
            </thead>
            <tbody>
            <?php if ($records === []) : ?>
                <tr><td colspan="6"><?php echo esc_html__('Chưa có hồ sơ bảo hành nào.', 'openwarranty'); ?></td></tr>
            <?php endif; ?>
            <?php foreach ($records as $record) : ?>
                <?php $period = openwarranty_record_period($record); ?>
                <tr>
                    <td><?php echo esc_html((string) $record->serial); ?></td>
                    <td><?php echo esc_html((string) $record->product_name); ?></td>
                    <td><?php echo esc_html((string) ($record->customer_phone ?? '')); ?></td>
                    <td><?php echo esc_html($period->startOn()->format('d/m/Y')); ?></td>
                    <td><?php echo esc_html($period->expiresOn()->format('d/m/Y')); ?></td>
                    <td><?php echo esc_html($period->isActive() ? __('Còn bảo hành', 'openwarranty') : __('Hết bảo hành', 'openwarranty')); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <p>
            <?php echo esc_html__('Shortcode tra cứu công khai:', 'openwarranty'); ?>
            <code>[openwarranty_lookup]</code>
        </p>
    </div>
    <?php
}

function openwarranty_lookup_rate_limited(): bool
{
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    $key = 'openwarranty_lookup_' . wp_hash($ip);
    $count = (int) get_transient($key);
    if ($count >= 20) {
        return true;
    }
    set_transient($key, $count + 1, HOUR_IN_SECONDS);
    return false;
}

function openwarranty_lookup_styles(): string
{
    static $printed = false;
    if ($printed) {
        return '';
    }
    $printed = true;

    return '<style>'
        . '.openwarranty-lookup{box-sizing:border-box;max-width:640px;margin:0 auto;padding:20px;border:1px solid #dbe3ee;border-radius:12px;background:#fff;color:#14213d}'
        . '.openwarranty-lookup *{box-sizing:border-box}'
        . '.openwarranty-lookup form{display:grid;grid-template-columns:1fr 1fr;gap:14px}'
        . '.openwarranty-field{display:flex;flex-direction:column;gap:6px;min-width:0}'
        . '.openwarranty-field label{font-weight:600}'
        . '.openwarranty-field input{width:100%;min-height:44px;padding:10px 12px;border:1px solid #b9c6da;border-radius:8px;font:inherit}'
        . '.openwarranty-lookup button{grid-column:1/-1;min-height:44px;padding:10px 16px;border:0;border-radius:8px;background:#0b5ed7;color:#fff;font:inherit;font-weight:700;cursor:pointer}'
        . '.openwarranty-message{margin:16px 0 0;padding:12px;border-radius:8px;background:#fff4e5;color:#7a4a00}'
        . '.openwarranty-result{display:grid;grid-template-columns:160px 1fr;gap:8px 16px;margin:18px 0 0}'
        . '.openwarranty-result dt{font-weight:600;color:#475569}'
        . '.openwarranty-result dd{margin:0;overflow-wrap:anywhere}'
        . '@media (max-width:767px){.openwarranty-lookup{padding:16px}.openwarranty-lookup form{grid-template-columns:1fr}.openwarranty-result{grid-template-columns:1fr;gap:2px 0}.openwarranty-result dd{margin-bottom:8px}}'
        . '</style>';
}

/**
 * Public lookup: serial AND the customer's phone number must both match,
 * and the result only ever shows a masked serial. A wrong phone, a missing
 * phone on the record, and an unknown serial all get the same message, so
 * the form cannot be used to probe which serials exist.
 */
function openwarranty_lookup_shortcode(): string
{
    $message = '';
    $record = null;

    if (isset($_POST['openwarranty_lookup_nonce'])) {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['openwarranty_lookup_nonce'])), 'openwarranty_lookup')) {
            $message = __('Vui lòng gửi lại biểu mẫu.', 'openwarranty');
        } elseif (openwarranty_lookup_rate_limited()) {
            $message = __('Bạn đã tra cứu quá nhiều lần. Vui lòng thử lại sau.', 'openwarranty');
        } else {
            $serial = sanitize_text_field(wp_unslash($_POST['openwarranty_serial'] ?? ''));
            $phone = sanitize_text_field(wp_unslash($_POST['openwarranty_phone'] ?? ''));
            $found = $serial !== '' ? openwarranty_find_record($serial) : null;
            if ($found !== null
                && WarrantyRecord::isValidPhone($phone)
                && hash_equals(
                    WarrantyRecord::normalizePhone((string) ($found->customer_phone ?? '')),
                    WarrantyRecord::normalizePhone($phone)
                )
                && (string) ($found->customer_phone ?? '') !== ''
            ) {
                $record = $found;
            } else {
                $message = __('Không tìm thấy hồ sơ bảo hành khớp với serial và số điện thoại đã nhập. Vui lòng kiểm tra lại hoặc liên hệ cửa hàng.', 'openwarranty');
            }
        }
    }

    ob_start();
    echo openwarranty_lookup_styles(); // phpcs:ignore WordPress.Security.EscapeOutput -- static CSS.
    ?>
    <div class="openwarranty-lookup">
        <form method="post">
            <?php wp_nonce_field('openwarranty_lookup', 'openwarranty_lookup_nonce'); ?>
            <div class="openwarranty-field">
                <label for="openwarranty-serial"><?php echo esc_html__('Serial / IMEI', 'openwarranty'); ?></label>
                <input id="openwarranty-serial" name="openwarranty_serial" type="text"
                       value="" autocomplete="off" required>
            </div>
            <div class="openwarranty-field">
                <label for="openwarranty-phone"><?php echo esc_html__('Số điện thoại mua hàng', 'openwarranty'); ?></label>
                <input id="openwarranty-phone" name="openwarranty_phone" type="tel"
                       value="" autocomplete="tel" inputmode="tel" placeholder="09xxxxxxxx" required>
            </div>
            <button type="submit"><?php echo esc_html__('Tra cứu bảo hành', 'openwarranty'); ?></button>
        </form>

        <?php if ($message !== '') : ?>
            <p class="openwarranty-message"><?php echo esc_html($message); ?></p>
        <?php endif; ?>

        <?php if ($record !== null) : ?>
            <?php $period = openwarranty_record_period($record); ?>
            <dl class="openwarranty-result">
                <dt><?php echo esc_html__('Sản phẩm', 'openwarranty'); ?></dt>
                <dd><?php echo esc_html((string) $record->product_name); ?></dd>
                <dt><?php echo esc_html__('Serial / IMEI', 'openwarranty'); ?></dt>
                <dd><?php echo esc_html(WarrantyRecord::maskSerial((string) $record->serial)); ?></dd>
                <dt><?php echo esc_html__('Ngày mua', 'openwarranty'); ?></dt>
                <dd><?php echo esc_html($period->startOn()->format('d/m/Y')); ?></dd>
                <dt><?php echo esc_html__('Hết hạn bảo hành', 'openwarranty'); ?></dt>
                <dd><?php echo esc_html($period->expiresOn()->format('d/m/Y')); ?></dd>
                <dt><?php echo esc_html__('Trạng thái', 'openwarranty'); ?></dt>
                <dd>
                    <?php if ($period->isActive()) : ?>
                        <?php
                        echo esc_html(sprintf(
                            /* translators: %d: days remaining. */
                            __('Còn bảo hành (còn %d ngày)', 'openwarranty'),
                            max(0, $period->daysRemaining())
                        ));
                        ?>
                    <?php else : ?>
                        <?php echo esc_html__('Hết bảo hành', 'openwarranty'); ?>
                    <?php endif; ?>
                </dd>
            </dl>
        <?php endif; ?>
    </div>
    <?php
    return (string) ob_get_clean();
}
add_shortcode('openwarranty_lookup', 'openwarranty_lookup_shortcode');
