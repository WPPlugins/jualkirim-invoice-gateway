<?php
/**
 * Plugin Name: JualKirim Invoice Gateway
 * Author URI: https://www.jualkirim.com
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Description: Integrasi JualKirim Invoice API untuk WooCommerce dan pembuatan invoice manual dari dashboard WordPress.
 * Version: 1.2.5
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: JualKirim
 * License: GPL-2.0-or-later
 * Text Domain: jualkirim-invoice-gateway
 */

if (!defined('ABSPATH')) {
    exit;
}

define('JKIG_VERSION', '1.2.2');
define('JKIG_OPTION', 'jkig_api_settings');
define('JKIG_TABLE', 'jualkirim_manual_invoices');

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage.
 * Order data is accessed through WooCommerce CRUD APIs.
 */
add_action('before_woocommerce_init', function() {
    if (class_exists('Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true
        );
    }
});

function jkig_settings() {
    $defaults = array(
        'enabled' => 'yes',
        'title' => 'JualKirim',
        'description' => 'Bayar menggunakan invoice JualKirim.',
        'api_base' => 'https://app.jualkirim.com/api/v1',
        'wordpress_api_key' => '',
        'api_key' => '',
        'settlement_type' => 'wallet',
        'bank_account_id' => '',
        'admin_fee_paid_by' => 'merchant',
        'logo_url' => '',
        'sync_interval' => '15',
    );
    return wp_parse_args(get_option(JKIG_OPTION, array()), $defaults);
}

function jkig_activate() {
    global $wpdb;
    $table = $wpdb->prefix . JKIG_TABLE;
    $charset = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $sql = "CREATE TABLE $table (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        invoice_id varchar(100) NOT NULL,
        invoice_number varchar(100) NOT NULL DEFAULT '',
        customer_name varchar(255) NOT NULL DEFAULT '',
        customer_email varchar(255) NOT NULL DEFAULT '',
        grand_total decimal(20,2) NOT NULL DEFAULT 0,
        status varchar(50) NOT NULL DEFAULT '',
        payment_link text NULL,
        response longtext NULL,
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY invoice_id (invoice_id)
    ) $charset;";
    dbDelta($sql);
    if (!wp_next_scheduled('jkig_sync_pending_invoices')) {
        wp_schedule_event(time() + 300, 'jkig_fifteen_minutes', 'jkig_sync_pending_invoices');
    }
}
register_activation_hook(__FILE__, 'jkig_activate');

function jkig_deactivate() {
    $timestamp = wp_next_scheduled('jkig_sync_pending_invoices');
    if ($timestamp) {
        wp_unschedule_event($timestamp, 'jkig_sync_pending_invoices');
    }
}
register_deactivation_hook(__FILE__, 'jkig_deactivate');

add_filter('cron_schedules', function($schedules) {
    $schedules['jkig_fifteen_minutes'] = array(
        'interval' => 900,
        'display' => __('Every 15 minutes (JualKirim)', 'jualkirim-invoice-gateway'),
    );
    return $schedules;
});

class JKIG_API {
    public static function request($method, $path, $body = null) {
        $settings = jkig_settings();
        $base = untrailingslashit($settings['api_base']);
        $url = $base . '/' . ltrim($path, '/');
        $parsed_url = wp_parse_url($url);

        if (empty($parsed_url['scheme']) || 'https' !== strtolower($parsed_url['scheme']) || empty($parsed_url['host'])) {
            return new WP_Error('jkig_invalid_api_url', 'API Base URL harus menggunakan HTTPS dan host yang valid.');
        }

        if (empty($settings['wordpress_api_key']) || empty($settings['api_key'])) {
            return new WP_Error('jkig_missing_credentials', 'X-WORDPRESS-API-KEY dan X-API-KEY harus diisi di pengaturan JualKirim.');
        }

        $args = array(
            'method' => strtoupper($method),
            'timeout' => 45,
            'redirection' => 0,
            'headers' => array(
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'X-WORDPRESS-API-KEY' => trim($settings['wordpress_api_key']),
                'X-API-KEY' => trim($settings['api_key']),
            ),
        );

        if ($body !== null) {
            $args['body'] = wp_json_encode($body);
        }

        $response = wp_safe_remote_request($url, $args);
        if (is_wp_error($response)) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $raw = wp_remote_retrieve_body($response);
        $data = json_decode($raw, true);

        if ($code < 200 || $code >= 300) {
            $message = is_array($data) && !empty($data['message'])
                ? sanitize_text_field($data['message'])
                : 'JualKirim API mengembalikan HTTP ' . $code;
            return new WP_Error('jkig_api_error', $message, array('status' => $code, 'body' => $data ?: $raw));
        }

        if (!is_array($data)) {
            return new WP_Error('jkig_invalid_response', 'Respons JualKirim bukan JSON yang valid.');
        }

        return $data;
    }

    public static function create_invoice($payload) {
        return self::request('POST', '/invoices', $payload);
    }

    public static function get_invoice($invoice_id) {
        return self::request('GET', '/invoices/' . rawurlencode($invoice_id));
    }
}

function jkig_extract_invoice_data($response) {
    if (is_wp_error($response)) {
        return $response;
    }
    if (empty($response['data']) || !is_array($response['data'])) {
        return new WP_Error('jkig_missing_data', 'Respons API tidak memiliki object data.');
    }
    $data = $response['data'];
    foreach (array('id', 'payment_link') as $required) {
        if (empty($data[$required])) {
            return new WP_Error('jkig_missing_field', 'Respons API tidak memiliki field ' . $required . '.');
        }
    }
    return array(
        'id' => sanitize_text_field($data['id']),
        'invoice_number' => isset($data['invoice_number']) ? sanitize_text_field($data['invoice_number']) : '',
        'status' => isset($data['status']) ? sanitize_text_field($data['status']) : 'created',
        'grand_total' => isset($data['grand_total']) ? (float) $data['grand_total'] : 0,
        'payment_link' => esc_url_raw($data['payment_link']),
    );
}

function jkig_format_amount($amount) {
    if (function_exists('wc_price')) {
        return wc_price((float) $amount);
    }
    return 'Rp ' . number_format((float) $amount, 0, ',', '.');
}

function jkig_common_payload_fields() {
    $s = jkig_settings();
    $payload = array(
        'settlement_type' => sanitize_text_field($s['settlement_type']),
        'admin_fee_paid_by' => sanitize_text_field($s['admin_fee_paid_by']),
    );
    if (!empty($s['bank_account_id'])) {
        $payload['bank_account_id'] = sanitize_text_field($s['bank_account_id']);
    }
    if (!empty($s['logo_url'])) {
        $payload['logo_url'] = esc_url_raw($s['logo_url']);
    }
    return $payload;
}

/**
 * WooCommerce payment gateway.
 */
add_action('plugins_loaded', function() {
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }

    class WC_Gateway_JKIG extends WC_Payment_Gateway {
        public function __construct() {
            $this->id = 'jualkirim_invoice';
            $this->method_title = 'JualKirim Invoice';
            $this->method_description = 'Buat invoice melalui JualKirim dan arahkan customer ke payment link.';
            $this->has_fields = false;
            $this->supports = array('products');
            $this->init_form_fields();
            $this->init_settings();

            $this->enabled = $this->get_option('enabled', 'yes');
            $this->title = $this->get_option('title', 'JualKirim');
            $this->description = $this->get_option('description', 'Bayar menggunakan invoice JualKirim.');

            add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        }

        public function init_form_fields() {
            $this->form_fields = array(
                'enabled' => array(
                    'title' => 'Aktifkan',
                    'type' => 'checkbox',
                    'label' => 'Aktifkan JualKirim Invoice',
                    'default' => 'yes',
                ),
                'title' => array(
                    'title' => 'Judul',
                    'type' => 'text',
                    'default' => 'JualKirim',
                ),
                'description' => array(
                    'title' => 'Deskripsi',
                    'type' => 'textarea',
                    'default' => 'Bayar menggunakan invoice JualKirim.',
                ),
            );
        }

        public function process_payment($order_id) {
            $order = wc_get_order($order_id);
            if (!$order) {
                wc_add_notice('Order WooCommerce tidak ditemukan.', 'error');
                return array('result' => 'failure');
            }

            $existing_link = $order->get_meta('_jkig_payment_link');
            if ($existing_link) {
                return array(
                    'result' => 'success',
                    'redirect' => esc_url_raw($existing_link),
                );
            }

            $payload = jkig_common_payload_fields();
            $payload = array_merge($payload, array(
                'customer_name' => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
                'customer_phone' => $order->get_billing_phone(),
                'customer_email' => $order->get_billing_email(),
                'customer_address' => trim(implode(', ', array_filter(array(
                    $order->get_billing_address_1(),
                    $order->get_billing_address_2(),
                    $order->get_billing_city(),
                    $order->get_billing_state(),
                    $order->get_billing_postcode(),
                    $order->get_billing_country(),
                )))),
                'notes' => 'WooCommerce order #' . $order->get_order_number(),
                'invoice_date' => current_time('Y-m-d'),
                'due_date' => current_datetime()->modify('+7 days')->format('Y-m-d'),
                'items' => array(),
                'tax_deductions' => array(),
            ));

            foreach ($order->get_items('line_item') as $item) {
                if (!$item instanceof WC_Order_Item_Product) {
                    continue;
                }
                $qty = max(1, (float) $item->get_quantity());
                $subtotal = (float) $item->get_subtotal();
                $total = (float) $item->get_total();
                $tax = (float) $item->get_total_tax();
                $unit_price = $subtotal / $qty;
                $discount = max(0, $subtotal - $total);
                $tax_percent = ($total > 0 && $tax > 0) ? round(($tax / $total) * 100, 4) : 0;

                $payload['items'][] = array(
                    'description' => $item->get_name(),
                    'qty' => $qty,
                    'unit' => 'pcs',
                    'price' => round($unit_price, 2),
                    'discount' => round($discount, 2),
                    'tax_percent' => $tax_percent,
                );
            }

            if (empty($payload['items'])) {
                wc_add_notice('Order tidak memiliki item yang dapat ditagihkan.', 'error');
                return array('result' => 'failure');
            }

            $response = JKIG_API::create_invoice($payload);
            $invoice = jkig_extract_invoice_data($response);
            if (is_wp_error($invoice)) {
                wc_add_notice('Gagal membuat invoice JualKirim: ' . $invoice->get_error_message(), 'error');
                $order->add_order_note('JualKirim: gagal membuat invoice - ' . $invoice->get_error_message());
                return array('result' => 'failure');
            }

            $order->update_meta_data('_jkig_invoice_id', $invoice['id']);
            $order->update_meta_data('_jkig_invoice_number', $invoice['invoice_number']);
            $order->update_meta_data('_jkig_payment_link', $invoice['payment_link']);
            $order->update_meta_data('_jkig_invoice_status', $invoice['status']);
            $order->update_status('on-hold', 'Invoice JualKirim dibuat: ' . $invoice['invoice_number']);
            $order->save();

            return array(
                'result' => 'success',
                'redirect' => $invoice['payment_link'],
            );
        }
    }

    add_filter('woocommerce_payment_gateways', function($gateways) {
        $gateways[] = 'WC_Gateway_JKIG';
        return $gateways;
    });
}, 11);

/**
 * Global settings page.
 */
add_action('admin_menu', function() {
    add_menu_page(
        'JualKirim Invoice',
        'JualKirim',
        'manage_woocommerce',
        'jkig-invoices',
        'jkig_render_manual_page',
        'dashicons-media-spreadsheet',
        56
    );
    add_submenu_page('jkig-invoices', 'Buat Invoice Manual', 'Buat Invoice', 'manage_woocommerce', 'jkig-invoices', 'jkig_render_manual_page');
    add_submenu_page('jkig-invoices', 'Pengaturan API', 'Pengaturan API', 'manage_options', 'jkig-settings', 'jkig_render_settings_page');
    // Hidden submenu: opened from invoice rows and WooCommerce order details.
    add_submenu_page(null, 'Detail Invoice JualKirim', 'Detail Invoice JualKirim', 'manage_woocommerce', 'jkig-invoice-detail', 'jkig_render_invoice_detail_page');
});

function jkig_render_settings_page() {
    if (!current_user_can('manage_options')) {
        return;
    }

    $s = jkig_settings();
    if (isset($_POST['jkig_save_settings'])) {
        check_admin_referer('jkig_save_settings_action');
        $new = array(
            'enabled' => 'yes',
            'title' => 'JualKirim',
            'description' => 'Bayar menggunakan invoice JualKirim.',
            'api_base' => isset($_POST['api_base']) ? esc_url_raw(trim(wp_unslash($_POST['api_base']))) : $s['api_base'],
            'wordpress_api_key' => !empty($_POST['wordpress_api_key']) ? sanitize_text_field(wp_unslash($_POST['wordpress_api_key'])) : $s['wordpress_api_key'],
            'api_key' => !empty($_POST['api_key']) ? sanitize_text_field(wp_unslash($_POST['api_key'])) : $s['api_key'],
            'settlement_type' => isset($_POST['settlement_type']) ? sanitize_text_field(wp_unslash($_POST['settlement_type'])) : $s['settlement_type'],
            'bank_account_id' => isset($_POST['bank_account_id']) ? sanitize_text_field(wp_unslash($_POST['bank_account_id'])) : $s['bank_account_id'],
            'admin_fee_paid_by' => isset($_POST['admin_fee_paid_by']) && 'customer' === sanitize_text_field(wp_unslash($_POST['admin_fee_paid_by'])) ? 'customer' : 'merchant',
            'logo_url' => isset($_POST['logo_url']) ? esc_url_raw(wp_unslash($_POST['logo_url'])) : $s['logo_url'],
            'sync_interval' => '15',
        );
        update_option(JKIG_OPTION, $new, false);
        $s = jkig_settings();
        echo '<div class="notice notice-success"><p>Pengaturan JualKirim berhasil disimpan.</p></div>';
    }

    ?>
    <div class="wrap">
        <h1>Pengaturan JualKirim Invoice</h1>
        <div class="notice notice-info inline">
            <p><strong>Belum memiliki Organization ID dan API Key?</strong></p>
            <p>Daftarkan akun organisasi melalui <a href="https://app.jualkirim.com/" target="_blank" rel="noopener noreferrer">app.jualkirim.com</a>. Setelah registrasi, hubungi tim JualKirim melalui WhatsApp <a href="https://wa.me/62895622261927" target="_blank" rel="noopener noreferrer">+62 895-6222-61927</a> untuk mendapatkan Organization ID, Organization X-API-KEY, dan WordPress API Secret yang diperlukan untuk aktivasi integrasi.</p>
            <p>Siapkan Organization ID saat menghubungi tim support. Kredensial API bersifat rahasia dan hanya boleh disimpan di pengaturan server WordPress.</p>
            <p>Dengan menggunakan layanan JualKirim, merchant juga dapat membaca <a href="https://www.jualkirim.com/terms-and-conditions" target="_blank" rel="noopener noreferrer">Syarat dan Ketentuan JualKirim</a>.</p>
        </div>
        <p>Kredensial dikirim dari server WordPress ke API JualKirim melalui koneksi HTTPS. Jangan memasukkan API Key ke JavaScript, halaman checkout, atau konten publik.</p>
        <form method="post">
            <?php wp_nonce_field('jkig_save_settings_action'); ?>
            <table class="form-table">
                <tr><th><label for="api_base">API Base URL</label></th><td><input class="regular-text" id="api_base" name="api_base" value="<?php echo esc_attr($s['api_base']); ?>" required><p class="description">Contoh: https://app.jualkirim.com/api/v1</p></td></tr>
                <tr><th><label for="wordpress_api_key">WordPress API Secret</label></th><td><input class="regular-text" type="password" autocomplete="new-password" id="wordpress_api_key" name="wordpress_api_key" value="" placeholder="<?php echo empty($s['wordpress_api_key']) ? 'Masukkan WordPress API Secret' : 'Tersimpan — kosongkan untuk mempertahankan'; ?>"></td></tr>
                <tr><th><label for="api_key">Organization X-API-KEY</label></th><td><input class="regular-text" type="password" autocomplete="new-password" id="api_key" name="api_key" value="" placeholder="<?php echo empty($s['api_key']) ? 'Masukkan Organization X-API-KEY' : 'Tersimpan — kosongkan untuk mempertahankan'; ?>"></td></tr>
                <tr><th><label for="settlement_type">Settlement Type</label></th><td><input class="regular-text" id="settlement_type" name="settlement_type" value="<?php echo esc_attr($s['settlement_type']); ?>"></td></tr>
                <tr><th><label for="bank_account_id">Bank Account ID</label></th><td><input class="regular-text" id="bank_account_id" name="bank_account_id" value="<?php echo esc_attr($s['bank_account_id']); ?>"><p class="description">UUID rekening bank organisasi. Kosongkan jika API mengizinkan.</p></td></tr>
                <tr><th><label for="admin_fee_paid_by">Admin Fee Paid By</label></th><td><select id="admin_fee_paid_by" name="admin_fee_paid_by"><option value="merchant" <?php selected($s['admin_fee_paid_by'], 'merchant'); ?>>merchant</option><option value="customer" <?php selected($s['admin_fee_paid_by'], 'customer'); ?>>customer</option></select></td></tr>
                <tr><th><label for="logo_url">Logo URL</label></th><td><input class="regular-text" id="logo_url" name="logo_url" value="<?php echo esc_attr($s['logo_url']); ?>"></td></tr>
            </table>
            <p><button class="button button-primary" type="submit" name="jkig_save_settings" value="1">Simpan Pengaturan</button></p>
        </form>
        <hr>
        <h2>Pengaturan WooCommerce</h2>
        <p>Aktifkan metode pembayaran <strong>JualKirim Invoice</strong> melalui WooCommerce → Pengaturan → Pembayaran.</p>
    </div>
    <?php
}


/**
 * Read the first existing key from an API object.
 */
function jkig_invoice_value($object, $keys, $default = '') {
    if (!is_array($object)) {
        return $default;
    }
    foreach ($keys as $key) {
        if (array_key_exists($key, $object) && $object[$key] !== null && $object[$key] !== '') {
            return $object[$key];
        }
    }
    return $default;
}

function jkig_invoice_date_display($value) {
    if (empty($value)) {
        return '-';
    }
    $timestamp = strtotime((string) $value);
    return $timestamp ? esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp)) : esc_html((string) $value);
}

function jkig_render_invoice_detail_page() {
    if (!current_user_can('manage_woocommerce')) {
        wp_die('Anda tidak memiliki izin untuk melihat detail invoice.');
    }

    $invoice_id = isset($_GET['invoice_id']) ? sanitize_text_field(wp_unslash($_GET['invoice_id'])) : '';
    if ($invoice_id === '') {
        echo '<div class="wrap"><h1>Detail Invoice JualKirim</h1><div class="notice notice-error"><p>Invoice ID tidak ditemukan.</p></div></div>';
        return;
    }

    $response = JKIG_API::get_invoice($invoice_id);
    echo '<div class="wrap">';
    echo '<h1>Detail Invoice JualKirim</h1>';
    echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=jkig-invoices')) . '">&larr; Kembali ke Invoice</a></p>';

    if (is_wp_error($response)) {
        echo '<div class="notice notice-error"><p>Gagal mengambil detail invoice: ' . esc_html($response->get_error_message()) . '</p></div></div>';
        return;
    }

    $data = isset($response['data']) && is_array($response['data']) ? $response['data'] : array();
    $invoice = isset($data['invoice']) && is_array($data['invoice']) ? $data['invoice'] : array();

    if (empty($invoice)) {
        echo '<div class="notice notice-error"><p>Response API tidak memiliki object data.invoice.</p></div></div>';
        return;
    }

    $invoice_number = jkig_invoice_value($invoice, array('invoice_number'), $invoice_id);
    $status = jkig_invoice_value($invoice, array('status'), '-');
    $status_label = jkig_invoice_value($data, array('status_label'), $status);
    $settlement = isset($data['settlement_status']) && is_array($data['settlement_status']) ? $data['settlement_status'] : array();
    $settlement_code = jkig_invoice_value($settlement, array('code'), '-');
    $settlement_label = jkig_invoice_value($settlement, array('label'), $settlement_code);
    $payment_link = jkig_invoice_value($data, array('payment_link'), jkig_invoice_value($invoice, array('payment_link'), ''));

    echo '<h2>' . esc_html($invoice_number) . '</h2>';
    echo '<table class="widefat striped" style="max-width:1000px;margin-bottom:20px"><tbody>';
    echo '<tr><th style="width:220px">Status Invoice</th><td>' . esc_html($status_label) . ' <code>(' . esc_html($status) . ')</code></td></tr>';
    echo '<tr><th>Status Settlement</th><td>' . esc_html($settlement_label) . ' <code>(' . esc_html($settlement_code) . ')</code></td></tr>';
    echo '<tr><th>Customer Total</th><td>' . wp_kses_post(jkig_format_amount((float) jkig_invoice_value($data, array('customer_total'), 0))) . '</td></tr>';
    echo '<tr><th>Payment Link</th><td>' . ($payment_link ? '<a href="' . esc_url($payment_link) . '" target="_blank" rel="noopener noreferrer">Buka halaman pembayaran</a>' : '-') . '</td></tr>';
    echo '</tbody></table>';

    $sections = array(
        'Informasi Invoice' => array(
            'invoice_number' => 'Nomor Invoice',
            'status' => 'Status',
            'settlement_type' => 'Settlement Type',
            'invoice_date' => 'Tanggal Invoice',
            'due_date' => 'Jatuh Tempo',
            'created_at' => 'Dibuat Pada',
            'updated_at' => 'Diperbarui Pada',
            'paid_at' => 'Dibayar Pada',
            'payment_method' => 'Metode Pembayaran',
            'admin_fee_paid_by' => 'Admin Fee Ditanggung',
            'admin_fee' => 'Admin Fee',
            'subtotal' => 'Subtotal',
            'total_discount' => 'Total Diskon',
            'total_tax' => 'Total Pajak',
            'total_deduction' => 'Total Potongan Pajak',
            'grand_total' => 'Grand Total',
            'theme_color' => 'Theme Color',
        ),
        'Informasi Customer' => array(
            'customer_name' => 'Nama Customer',
            'customer_phone' => 'Telepon',
            'customer_email' => 'Email',
            'customer_address' => 'Alamat',
            'notes' => 'Catatan',
        ),
        'Informasi Rekening' => array(
            'bank_account' => 'Rekening Bank',
            'bank_account_id' => 'Bank Account ID',
        ),
    );

    foreach ($sections as $section_title => $fields) {
        echo '<h2>' . esc_html($section_title) . '</h2>';
        echo '<table class="widefat striped" style="max-width:1000px;margin-bottom:20px"><tbody>';
        foreach ($fields as $key => $label) {
            $value = array_key_exists($key, $invoice) ? $invoice[$key] : null;
            if ($value === null || $value === '') {
                continue;
            }
            if (in_array($key, array('invoice_date', 'due_date', 'created_at', 'updated_at', 'paid_at'), true)) {
                $display = jkig_invoice_date_display($value);
            } elseif (in_array($key, array('admin_fee', 'subtotal', 'total_discount', 'total_tax', 'total_deduction', 'grand_total'), true)) {
                $display = jkig_format_amount((float) $value);
                $display = wp_kses_post($display);
            } elseif (is_array($value)) {
                $display = esc_html(wp_json_encode($value));
            } else {
                $display = nl2br(esc_html((string) $value));
            }
            echo '<tr><th style="width:220px">' . esc_html($label) . '</th><td>' . wp_kses_post($display) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    $items = isset($invoice['items']) && is_array($invoice['items']) ? $invoice['items'] : array();
    echo '<h2>Item Invoice</h2>';
    if ($items) {
        echo '<table class="widefat striped" style="margin-bottom:20px"><thead><tr><th>Deskripsi</th><th>Qty</th><th>Unit</th><th>Harga</th><th>Diskon</th><th>Pajak (%)</th><th>Total</th></tr></thead><tbody>';
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $description = jkig_invoice_value($item, array('description', 'name'), '-');
            $qty = jkig_invoice_value($item, array('qty', 'quantity'), 0);
            $unit = jkig_invoice_value($item, array('unit'), '-');
            $price = jkig_invoice_value($item, array('price', 'unit_price'), 0);
            $discount = jkig_invoice_value($item, array('discount'), 0);
            $tax_percent = jkig_invoice_value($item, array('tax_percent'), 0);
            $line_total = jkig_invoice_value($item, array('total', 'line_total', 'subtotal'), null);
            echo '<tr><td>' . esc_html($description) . '</td><td>' . esc_html((string) $qty) . '</td><td>' . esc_html($unit) . '</td><td>' . wp_kses_post(jkig_format_amount((float) $price)) . '</td><td>' . wp_kses_post(jkig_format_amount((float) $discount)) . '</td><td>' . esc_html((string) $tax_percent) . '%</td><td>' . ($line_total !== null ? wp_kses_post(jkig_format_amount((float) $line_total)) : '-') . '</td></tr>';
        }
        echo '</tbody></table>';
    } else {
        echo '<p>Tidak ada item invoice pada response API.</p>';
    }

    $deductions = isset($invoice['tax_deductions']) && is_array($invoice['tax_deductions']) ? $invoice['tax_deductions'] : array();
    echo '<h2>Potongan Pajak</h2>';
    if ($deductions) {
        echo '<table class="widefat striped" style="max-width:800px;margin-bottom:20px"><thead><tr><th>Nama</th><th>Tarif (%)</th><th>Jumlah</th></tr></thead><tbody>';
        foreach ($deductions as $deduction) {
            if (!is_array($deduction)) continue;
            echo '<tr><td>' . esc_html((string) jkig_invoice_value($deduction, array('name'), '-')) . '</td><td>' . esc_html((string) jkig_invoice_value($deduction, array('rate_percent'), 0)) . '%</td><td>' . wp_kses_post(jkig_format_amount((float) jkig_invoice_value($deduction, array('amount', 'total'), 0))) . '</td></tr>';
        }
        echo '</tbody></table>';
    } else {
        echo '<p>Tidak ada potongan pajak.</p>';
    }

    echo '<p><small>Detail diambil langsung dari endpoint GET /api/v1/invoices/{id}. Status invoice menggunakan data.invoice.status.</small></p>';
    echo '</div>';
}

function jkig_render_manual_page() {
    if (!current_user_can('manage_woocommerce')) {
        return;
    }

    $result_notice = '';
    if (isset($_POST['jkig_create_manual_invoice'])) {
        check_admin_referer('jkig_create_manual_invoice_action');

        $items_raw = isset($_POST['items_json']) ? wp_unslash($_POST['items_json']) : '';
        $items = json_decode($items_raw, true);
        if (!is_array($items) || empty($items)) {
            $result_notice = '<div class="notice notice-error"><p>Items harus berupa JSON array yang valid dan tidak boleh kosong.</p></div>';
        } else {
            $payload = jkig_common_payload_fields();
            $payload = array_merge($payload, array(
                'customer_name' => sanitize_text_field(wp_unslash($_POST['customer_name'] ?? '')),
                'customer_phone' => sanitize_text_field(wp_unslash($_POST['customer_phone'] ?? '')),
                'customer_email' => sanitize_email(wp_unslash($_POST['customer_email'] ?? '')),
                'customer_address' => sanitize_textarea_field(wp_unslash($_POST['customer_address'] ?? '')),
                'notes' => sanitize_textarea_field(wp_unslash($_POST['notes'] ?? '')),
                'invoice_date' => sanitize_text_field(wp_unslash($_POST['invoice_date'] ?? current_time('Y-m-d'))),
                'due_date' => sanitize_text_field(wp_unslash($_POST['due_date'] ?? '')),
                'items' => array(),
                'tax_deductions' => array(),
            ));

            foreach ($items as $item) {
                if (!is_array($item)) continue;
                $payload['items'][] = array(
                    'description' => sanitize_text_field($item['description'] ?? ''),
                    'qty' => (float) ($item['qty'] ?? 1),
                    'unit' => sanitize_text_field($item['unit'] ?? 'pcs'),
                    'price' => (float) ($item['price'] ?? 0),
                    'discount' => (float) ($item['discount'] ?? 0),
                    'tax_percent' => (float) ($item['tax_percent'] ?? 0),
                );
            }

            $deductions_raw = isset($_POST['tax_deductions_json']) ? wp_unslash($_POST['tax_deductions_json']) : '[]';
            $deductions = json_decode($deductions_raw, true);
            if (is_array($deductions)) {
                foreach ($deductions as $deduction) {
                    if (!is_array($deduction)) continue;
                    $payload['tax_deductions'][] = array(
                        'name' => sanitize_text_field($deduction['name'] ?? ''),
                        'rate_percent' => (float) ($deduction['rate_percent'] ?? 0),
                    );
                }
            }

            if (empty($payload['customer_name']) || empty($payload['customer_email']) || empty($payload['items'])) {
                $result_notice = '<div class="notice notice-error"><p>Nama customer, email, dan minimal satu item wajib diisi.</p></div>';
            } else {
                $response = JKIG_API::create_invoice($payload);
                $invoice = jkig_extract_invoice_data($response);
                if (is_wp_error($invoice)) {
                    $result_notice = '<div class="notice notice-error"><p>Gagal membuat invoice: ' . esc_html($invoice->get_error_message()) . '</p></div>';
                } else {
                    global $wpdb;
                    $table = $wpdb->prefix . JKIG_TABLE;
                    $wpdb->insert($table, array(
                        'invoice_id' => $invoice['id'],
                        'invoice_number' => $invoice['invoice_number'],
                        'customer_name' => $payload['customer_name'],
                        'customer_email' => $payload['customer_email'],
                        'grand_total' => $invoice['grand_total'],
                        'status' => $invoice['status'],
                        'payment_link' => $invoice['payment_link'],
                        'response' => wp_json_encode($response),
                        'created_at' => current_time('mysql'),
                        'updated_at' => current_time('mysql'),
                    ), array('%s','%s','%s','%s','%f','%s','%s','%s','%s','%s'));

                    $result_notice = '<div class="notice notice-success"><p>Invoice berhasil dibuat: <strong>' . esc_html($invoice['invoice_number']) . '</strong> — <a href="' . esc_url($invoice['payment_link']) . '" target="_blank" rel="noopener">Buka payment link</a></p></div>';
                }
            }
        }
    }

    global $wpdb;
    $table = $wpdb->prefix . JKIG_TABLE;
    $rows = $wpdb->get_results("SELECT * FROM $table ORDER BY id DESC LIMIT 20");
    ?>
    <div class="wrap">
        <h1>Buat Invoice JualKirim Manual</h1>
        <?php echo $result_notice; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
        <p>Isi data customer dan item invoice. Format item menggunakan JSON array sesuai kontrak API JualKirim.</p>
        <form method="post">
            <?php wp_nonce_field('jkig_create_manual_invoice_action'); ?>
            <table class="form-table">
                <tr><th><label for="customer_name">Nama Customer</label></th><td><input class="regular-text" required id="customer_name" name="customer_name"></td></tr>
                <tr><th><label for="customer_phone">Telepon</label></th><td><input class="regular-text" id="customer_phone" name="customer_phone"></td></tr>
                <tr><th><label for="customer_email">Email</label></th><td><input class="regular-text" type="email" required id="customer_email" name="customer_email"></td></tr>
                <tr><th><label for="customer_address">Alamat</label></th><td><textarea class="large-text" rows="2" id="customer_address" name="customer_address"></textarea></td></tr>
                <tr><th><label for="notes">Catatan</label></th><td><textarea class="large-text" rows="2" id="notes" name="notes"></textarea></td></tr>
                <tr><th><label for="invoice_date">Tanggal Invoice</label></th><td><input type="date" id="invoice_date" name="invoice_date" value="<?php echo esc_attr(current_time('Y-m-d')); ?>"></td></tr>
                <tr><th><label for="due_date">Jatuh Tempo</label></th><td><input type="date" id="due_date" name="due_date" value="<?php echo esc_attr(current_datetime()->modify('+14 days')->format('Y-m-d')); ?>"></td></tr>
                <tr><th><label for="items_json">Items JSON</label></th><td><textarea class="large-text code" rows="9" required id="items_json" name="items_json">[
  {
    "description": "Jasa desain logo",
    "qty": 1,
    "unit": "pcs",
    "price": 150000,
    "discount": 0,
    "tax_percent": 11
  }
]</textarea></td></tr>
                <tr><th><label for="tax_deductions_json">Tax Deductions JSON</label></th><td><textarea class="large-text code" rows="4" id="tax_deductions_json" name="tax_deductions_json">[
  {
    "name": "PPh 23",
    "rate_percent": 2
  }
]</textarea></td></tr>
            </table>
            <p><button class="button button-primary" type="submit" name="jkig_create_manual_invoice" value="1">Buat Invoice</button></p>
        </form>

        <hr>
        <h2>20 Invoice Manual Terbaru</h2>
        <table class="widefat striped">
            <thead><tr><th>Invoice</th><th>Customer</th><th>Total</th><th>Status</th><th>Payment Link</th><th>Aksi</th></tr></thead>
            <tbody>
            <?php if ($rows) : foreach ($rows as $row) : ?>
                <tr>
                    <td><?php echo esc_html($row->invoice_number ?: $row->invoice_id); ?></td>
                    <td><?php echo esc_html($row->customer_name . ' (' . $row->customer_email . ')'); ?></td>
                    <td><?php echo wp_kses_post(jkig_format_amount((float) $row->grand_total)); ?></td>
                    <td><?php echo esc_html($row->status); ?></td>
                    <td><a href="<?php echo esc_url($row->payment_link); ?>" target="_blank" rel="noopener">Bayar</a></td>
                    <td>
                        <a class="button button-small" href="<?php echo esc_url(add_query_arg(array('page' => 'jkig-invoice-detail', 'invoice_id' => $row->invoice_id), admin_url('admin.php'))); ?>">Detail</a>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block">
                            <?php wp_nonce_field('jkig_refresh_manual_' . $row->id); ?>
                            <input type="hidden" name="action" value="jkig_refresh_manual">
                            <input type="hidden" name="row_id" value="<?php echo esc_attr($row->id); ?>">
                            <button class="button button-small" type="submit">Cek Status</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; else : ?>
                <tr><td colspan="6">Belum ada invoice manual.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php
}

add_action('admin_post_jkig_refresh_manual', function() {
    if (!current_user_can('manage_woocommerce')) {
        wp_die('Anda tidak memiliki izin.');
    }
    $row_id = absint($_POST['row_id'] ?? 0);
    check_admin_referer('jkig_refresh_manual_' . $row_id);

    global $wpdb;
    $table = $wpdb->prefix . JKIG_TABLE;
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $row_id));
    if ($row) {
        $response = JKIG_API::get_invoice($row->invoice_id);
        if (!is_wp_error($response) && isset($response['data']['invoice']['status'])) {
            $status = sanitize_text_field($response['data']['invoice']['status']);
            $wpdb->update($table, array(
                'status' => $status,
                'response' => wp_json_encode($response),
                'updated_at' => current_time('mysql'),
            ), array('id' => $row_id), array('%s','%s','%s'), array('%d'));
        }
    }
    wp_safe_redirect(admin_url('admin.php?page=jkig-invoices'));
    exit;
});

/**
 * Status synchronization for WooCommerce orders and manual invoices.
 */
function jkig_is_paid_status($status) {
    $status = strtolower((string) $status);
    return in_array($status, array('paid', 'completed', 'settled', 'success', 'succeeded'), true);
}

add_action('jkig_sync_pending_invoices', function() {
    if (!class_exists('WooCommerce')) {
        return;
    }

    $orders = wc_get_orders(array(
        'limit' => 50,
        'status' => array('on-hold', 'pending'),
        'meta_key' => '_jkig_invoice_id',
        'return' => 'objects',
    ));

    foreach ($orders as $order) {
        $invoice_id = $order->get_meta('_jkig_invoice_id');
        if (!$invoice_id) continue;

        $response = JKIG_API::get_invoice($invoice_id);
        if (is_wp_error($response) || empty($response['data']['invoice']['status'])) continue;

        $status = sanitize_text_field($response['data']['invoice']['status']);
        $previous_status = (string) $order->get_meta('_jkig_invoice_status');
        $order->update_meta_data('_jkig_invoice_status', $status);
        if (strtolower($previous_status) !== strtolower($status)) {
            $order->add_order_note('JualKirim invoice status diperbarui: ' . $status);
        }

        if (jkig_is_paid_status($status)) {
            $order->payment_complete();
        } elseif (in_array(strtolower($status), array('cancelled', 'canceled', 'expired', 'failed'), true)) {
            $order->update_status('cancelled', 'Invoice JualKirim berstatus ' . $status);
        }
        $order->save();
    }

    global $wpdb;
    $table = $wpdb->prefix . JKIG_TABLE;
    $manual_rows = $wpdb->get_results("SELECT * FROM $table WHERE status NOT IN ('paid','completed','settled','success','succeeded','cancelled','canceled','expired','failed') ORDER BY id ASC LIMIT 50");
    foreach ($manual_rows as $row) {
        $response = JKIG_API::get_invoice($row->invoice_id);
        if (!is_wp_error($response) && isset($response['data']['invoice']['status'])) {
            $status = sanitize_text_field($response['data']['invoice']['status']);
            $wpdb->update($table, array(
                'status' => $status,
                'response' => wp_json_encode($response),
                'updated_at' => current_time('mysql'),
            ), array('id' => $row->id), array('%s','%s','%s'), array('%d'));
        }
    }
});

/**
 * Show JualKirim metadata on WooCommerce order admin.
 */
add_action('woocommerce_admin_order_data_after_order_details', function($order) {
    $invoice_id = $order->get_meta('_jkig_invoice_id');
    if (!$invoice_id) return;
    echo '<p><strong>JualKirim Invoice:</strong> ' . esc_html($order->get_meta('_jkig_invoice_number')) . '<br>';
    echo '<strong>Status:</strong> ' . esc_html($order->get_meta('_jkig_invoice_status')) . '<br>';
    $link = $order->get_meta('_jkig_payment_link');
    if ($link) {
        echo '<a href="' . esc_url($link) . '" target="_blank" rel="noopener noreferrer">Buka Payment Link</a><br>';
    }
    $detail_url = add_query_arg(
        array('page' => 'jkig-invoice-detail', 'invoice_id' => $invoice_id),
        admin_url('admin.php')
    );
    echo '<a class="button button-small" href="' . esc_url($detail_url) . '">Lihat Detail Invoice dari JualKirim</a>';
    echo '</p>';
});
