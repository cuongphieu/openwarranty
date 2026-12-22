<?php
/**
 * Plugin Name:       OpenWarranty for WooCommerce
 * Plugin URI:        https://github.com/cuongphieu/openwarranty
 * Description:       Serial and warranty tracking for WooCommerce electronics retailers, with a public warranty lookup shortcode and CSV import.
 * Version:           0.2.0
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

const OPENWARRANTY_VERSION = '0.2.0';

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

function openwarranty_can_manage(): bool
{
    return current_user_can('manage_woocommerce') || current_user_can('manage_options');
}

/**
 * Creates or updates one warranty record, keyed by normalized serial.
 *
 * @return true|WP_Error
 */
function openwarranty_save_record(string $serial, string $productName, string $purchasedOn, int $warrantyMonths)
{
    global $wpdb;

    $serial = trim($serial);
    $productName = trim($productName);
    $date = DateTimeImmutable::createFromFormat('Y-m-d', $purchasedOn);

    if ($serial === '' || $productName === '') {
        return new WP_Error('openwarranty_required', __('Serial and product name are required.', 'openwarranty'));
    }
    if ($date === false || $date->format('Y-m-d') !== $purchasedOn) {
        return new WP_Error('openwarranty_date', __('Purchase date must use YYYY-MM-DD.', 'openwarranty'));
    }
    if ($warrantyMonths < 0 || $warrantyMonths > 240) {
        return new WP_Error('openwarranty_months', __('Warranty months must be from 0 to 240.', 'openwarranty'));
    }

    $now = current_time('mysql');
    $table = openwarranty_table_name();
    $result = $wpdb->query(
        $wpdb->prepare(
            "INSERT INTO {$table}
                (serial, serial_normalized, product_name, purchased_on, warranty_months, created_at, updated_at)
             VALUES (%s, %s, %s, %s, %d, %s, %s)
             ON DUPLICATE KEY UPDATE
                serial = VALUES(serial),
                product_name = VALUES(product_name),
                purchased_on = VALUES(purchased_on),
                warranty_months = VALUES(warranty_months),
                updated_at = VALUES(updated_at)",
            $serial,
            WarrantyRecord::normalizeSerial($serial),
            $productName,
            $purchasedOn,
            $warrantyMonths,
            $now,
            $now
        )
    );

    if ($result === false) {
        return new WP_Error('openwarranty_db', __('Could not save the warranty record.', 'openwarranty'));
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

        openwarranty_save_record($serial, $item->get_name(), $purchasedOn, $months);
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
        return [__('You do not have permission to manage warranty records.', 'openwarranty')];
    }
    check_admin_referer('openwarranty_admin');

    $action = sanitize_key(wp_unslash($_POST['openwarranty_action']));

    if ($action === 'add') {
        $result = openwarranty_save_record(
            sanitize_text_field(wp_unslash($_POST['serial'] ?? '')),
            sanitize_text_field(wp_unslash($_POST['product_name'] ?? '')),
            sanitize_text_field(wp_unslash($_POST['purchased_on'] ?? '')),
            absint($_POST['warranty_months'] ?? 12)
        );
        return is_wp_error($result)
            ? [$result->get_error_message()]
            : [__('Warranty record saved.', 'openwarranty')];
    }

    if ($action === 'import') {
        if (empty($_FILES['openwarranty_csv']['tmp_name']) || !is_uploaded_file($_FILES['openwarranty_csv']['tmp_name'])) {
            return [__('Choose a CSV file to import.', 'openwarranty')];
        }
        if ((int) ($_FILES['openwarranty_csv']['size'] ?? 0) > 2 * MB_IN_BYTES) {
            return [__('CSV file is larger than 2 MB.', 'openwarranty')];
        }

        $contents = file_get_contents($_FILES['openwarranty_csv']['tmp_name']);
        if ($contents === false) {
            return [__('Could not read the CSV file.', 'openwarranty')];
        }

        $parsed = OpenWarrantyCsvImport::parse($contents);
        $saved = 0;
        foreach ($parsed['rows'] as $row) {
            $result = openwarranty_save_record(
                $row['serial'],
                $row['product_name'],
                $row['purchased_on'],
                $row['warranty_months']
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
                __('Imported %d warranty records.', 'openwarranty'),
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
        wp_die(esc_html__('You do not have permission to manage warranty records.', 'openwarranty'));
    }

    $notices = openwarranty_handle_admin_submission();
    $records = openwarranty_recent_records();
    ?>
    <div class="wrap">
        <h1><?php echo esc_html__('OpenWarranty', 'openwarranty'); ?></h1>

        <?php foreach ($notices as $notice) : ?>
            <div class="notice notice-info is-dismissible"><p><?php echo esc_html($notice); ?></p></div>
        <?php endforeach; ?>

        <h2><?php echo esc_html__('Add warranty record', 'openwarranty'); ?></h2>
        <form method="post">
            <?php wp_nonce_field('openwarranty_admin'); ?>
            <input type="hidden" name="openwarranty_action" value="add">
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="ow-serial"><?php echo esc_html__('Serial / IMEI', 'openwarranty'); ?></label></th>
                    <td><input id="ow-serial" name="serial" type="text" class="regular-text" required></td>
                </tr>
                <tr>
                    <th scope="row"><label for="ow-product"><?php echo esc_html__('Product name', 'openwarranty'); ?></label></th>
                    <td><input id="ow-product" name="product_name" type="text" class="regular-text" required></td>
                </tr>
                <tr>
                    <th scope="row"><label for="ow-purchased"><?php echo esc_html__('Purchase date', 'openwarranty'); ?></label></th>
                    <td><input id="ow-purchased" name="purchased_on" type="date" required></td>
                </tr>
                <tr>
                    <th scope="row"><label for="ow-months"><?php echo esc_html__('Warranty (months)', 'openwarranty'); ?></label></th>
                    <td><input id="ow-months" name="warranty_months" type="number" min="0" max="240" value="12" required></td>
                </tr>
            </table>
            <?php submit_button(__('Save record', 'openwarranty')); ?>
        </form>

        <h2><?php echo esc_html__('Import CSV', 'openwarranty'); ?></h2>
        <p><code>serial,product_name,purchased_on,warranty_months</code></p>
        <form method="post" enctype="multipart/form-data">
            <?php wp_nonce_field('openwarranty_admin'); ?>
            <input type="hidden" name="openwarranty_action" value="import">
            <input type="file" name="openwarranty_csv" accept=".csv,text/csv" required>
            <?php submit_button(__('Import records', 'openwarranty'), 'secondary', 'submit', false); ?>
        </form>

        <h2><?php echo esc_html__('Recent records', 'openwarranty'); ?></h2>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th><?php echo esc_html__('Serial', 'openwarranty'); ?></th>
                    <th><?php echo esc_html__('Product', 'openwarranty'); ?></th>
                    <th><?php echo esc_html__('Purchased', 'openwarranty'); ?></th>
                    <th><?php echo esc_html__('Expires', 'openwarranty'); ?></th>
                    <th><?php echo esc_html__('Status', 'openwarranty'); ?></th>
                </tr>
            </thead>
            <tbody>
            <?php if ($records === []) : ?>
                <tr><td colspan="5"><?php echo esc_html__('No warranty records yet.', 'openwarranty'); ?></td></tr>
            <?php endif; ?>
            <?php foreach ($records as $record) : ?>
                <?php $period = openwarranty_record_period($record); ?>
                <tr>
                    <td><?php echo esc_html((string) $record->serial); ?></td>
                    <td><?php echo esc_html((string) $record->product_name); ?></td>
                    <td><?php echo esc_html($period->startOn()->format('d/m/Y')); ?></td>
                    <td><?php echo esc_html($period->expiresOn()->format('d/m/Y')); ?></td>
                    <td><?php echo esc_html($period->isActive() ? __('Active', 'openwarranty') : __('Expired', 'openwarranty')); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <p>
            <?php echo esc_html__('Public lookup shortcode:', 'openwarranty'); ?>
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

function openwarranty_lookup_shortcode(): string
{
    $serial = '';
    $message = '';
    $record = null;

    if (isset($_POST['openwarranty_lookup_nonce'])) {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['openwarranty_lookup_nonce'])), 'openwarranty_lookup')) {
            $message = __('Please submit the form again.', 'openwarranty');
        } elseif (openwarranty_lookup_rate_limited()) {
            $message = __('Too many lookups. Please try again later.', 'openwarranty');
        } else {
            $serial = sanitize_text_field(wp_unslash($_POST['openwarranty_serial'] ?? ''));
            $record = $serial !== '' ? openwarranty_find_record($serial) : null;
            if ($record === null) {
                $message = __('No warranty record was found for this serial number.', 'openwarranty');
            }
        }
    }

    ob_start();
    ?>
    <div class="openwarranty-lookup">
        <form method="post">
            <?php wp_nonce_field('openwarranty_lookup', 'openwarranty_lookup_nonce'); ?>
            <label for="openwarranty-serial"><?php echo esc_html__('Serial / IMEI', 'openwarranty'); ?></label>
            <input id="openwarranty-serial" name="openwarranty_serial" type="text"
                   value="<?php echo esc_attr($serial); ?>" autocomplete="off" required>
            <button type="submit"><?php echo esc_html__('Check warranty', 'openwarranty'); ?></button>
        </form>

        <?php if ($message !== '') : ?>
            <p class="openwarranty-message"><?php echo esc_html($message); ?></p>
        <?php endif; ?>

        <?php if ($record !== null) : ?>
            <?php $period = openwarranty_record_period($record); ?>
            <dl class="openwarranty-result">
                <dt><?php echo esc_html__('Product', 'openwarranty'); ?></dt>
                <dd><?php echo esc_html((string) $record->product_name); ?></dd>
                <dt><?php echo esc_html__('Serial', 'openwarranty'); ?></dt>
                <dd><?php echo esc_html((string) $record->serial); ?></dd>
                <dt><?php echo esc_html__('Purchase date', 'openwarranty'); ?></dt>
                <dd><?php echo esc_html($period->startOn()->format('d/m/Y')); ?></dd>
                <dt><?php echo esc_html__('Warranty expires', 'openwarranty'); ?></dt>
                <dd><?php echo esc_html($period->expiresOn()->format('d/m/Y')); ?></dd>
                <dt><?php echo esc_html__('Status', 'openwarranty'); ?></dt>
                <dd>
                    <?php if ($period->isActive()) : ?>
                        <?php
                        echo esc_html(sprintf(
                            /* translators: %d: days remaining. */
                            __('Active (%d days remaining)', 'openwarranty'),
                            max(0, $period->daysRemaining())
                        ));
                        ?>
                    <?php else : ?>
                        <?php echo esc_html__('Expired', 'openwarranty'); ?>
                    <?php endif; ?>
                </dd>
            </dl>
        <?php endif; ?>
    </div>
    <?php
    return (string) ob_get_clean();
}
add_shortcode('openwarranty_lookup', 'openwarranty_lookup_shortcode');

/**
 * Adds a warranty lookup tab to WooCommerce product pages.
 *
 * @param array<string, array{title: string, priority: int, callback: callable}> $tabs
 * @return array<string, array{title: string, priority: int, callback: callable}>
 */
function openwarranty_product_tab(array $tabs): array
{
    $tabs['openwarranty'] = [
        'title' => __('Warranty lookup', 'openwarranty'),
        'priority' => 60,
        'callback' => static function (): void {
            echo do_shortcode('[openwarranty_lookup]');
        },
    ];
    return $tabs;
}
add_filter('woocommerce_product_tabs', 'openwarranty_product_tab');
