<?php
/**
 * Plugin Name: MAX Autopost (Free)
 * Description: Автопостинг из WordPress в MAX (platform-api2.max.ru): одно сообщение (IMAGE + TEXT + КНОПКА), image.payload = {token}/{url}, очередь WP-Cron, retry, логи.
 * Version: 1.12.1
 * Author: Dr.Slon
 * Requires PHP: 8.0
 * Update URI: https://github.com/A-Krivoshen/max-autopost/
 */

if (!defined('ABSPATH')) exit;

// class_exists() is already true here: PHP declares this file's class while compiling it.
// A runtime constant still stops a second copy (GitHub folder and the WordPress.org build).
if (defined('KRV_MAX_AUTOPOST_LOADED')) { return; }
define('KRV_MAX_AUTOPOST_LOADED', true);

require_once __DIR__ . '/includes/class-krv-max-github-updater.php';

final class KRV_MAX_Autopost {

    private const OPT     = 'krv_max_autopost';
    private const LOG_OPT = 'krv_max_autopost_logs';
    private const VER_OPT = 'krv_max_autopost_ver';
    private const CUTOFF_OPT = 'krv_max_autopost_queue_cutoff';
    private const INSTALL_STAMP_OPT = 'krv_max_autopost_install_stamp';
    private const WORKER_ENABLED_OPT = 'krv_max_autopost_worker_enabled';

    private const VERSION = '1.12.1';
    private const UPDATE_REPO_URL = 'https://github.com/A-Krivoshen/max-autopost/';
    /** MAX Bot API host (migration from platform-api.max.ru → platform-api2.max.ru before 2026-07-19). */
    private const API_HOST = 'https://platform-api2.max.ru';

    private const META_STATUS   = '_krv_max_status';   // queued|sent|partial_success|error
    private const META_ERROR    = '_krv_max_error';
    private const META_ATTEMPTS = '_krv_max_attempts';
    private const META_NEXTTRY  = '_krv_max_next_try';
    private const META_QUEUEDAT = '_krv_max_queued_at';
    private const META_QSTAMP   = '_krv_max_queue_stamp';
    private const META_SENTHASH = '_krv_max_sent_hash';
    /** Previous hash kept when an operator explicitly requeues an already sent post. */
    private const META_SENTHASH_PREV = '_krv_max_sent_hash_prev';
    private const META_TARGET_RESULTS = '_krv_max_target_results';

    private const META_DISABLE  = '_krv_max_disable';
    private const META_OVERRIDE = '_krv_max_override';

    private const CRON_HOOK     = 'krv_max_autopost_cron';
    private const CRON_SCHEDULE = 'krv_max_minute';
    private const CRON_LOCK_KEY = 'krv_max_autopost_lock';
    private const UPGRADE_NOTICE_OPT = 'krv_max_autopost_upgrade_notice';

    private const GITHUB_REPO_URL = 'https://github.com/A-Krivoshen/max-autopost';
    /** Russian Trusted Root + Sub CA (MinTsifry / gosuslugi). Appended to system/WP CA, never used alone. */
    private const CA_BUNDLE_FILE = __DIR__ . '/assets/certs/russian-trusted-ca.pem';

    private const MIN_TEXT   = 200;
    private const MAX_TEXT   = 3900;
    private const API_TEXT_MAX = 4000;
    private const BATCH_LIMIT = 1;
    private const LOG_LIMIT   = 50;
    /** Max posts touched per bulk queue/requeue click (avoid timeouts / accidental mass send). */
    private const REQUEUE_BATCH = 50;
    /** One queue run must finish before the 55s cron lock expires. */
    private const RUN_BUDGET_SEC = 45;
    private const CRON_LOCK_TTL = 55;
    private const SEND_LOCK_TTL = 120;
    private const STALE_QUEUE_DAYS_DEFAULT = 14;
    private const CRON_STALE_SEC = 1800;
    private const BATCH_PER_RUN_MAX = 20;
    private const CLI_LIMIT_MAX = 50;

    // Retry backoff (attempt 1..N). After last element -> error.
    private static array $backoff = [60, 180, 600, 1800, 3600];

    /** @var array<int,string> Posts queued in this request => install stamp at that moment. */
    private static array $queued_in_request = [];

    public static function init(): void {
        self::maybe_handle_upgrade();
        self::init_update_checker();

        add_filter('cron_schedules', [__CLASS__, 'cron_schedules']);

        add_action('admin_menu', [__CLASS__, 'admin_menu']);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [__CLASS__, 'plugin_action_links']);
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_action('admin_notices', [__CLASS__, 'admin_notices']);

        add_action('transition_post_status', [__CLASS__, 'queue_on_publish'], 10, 3);
        // future→publish is already delivered by transition_post_status.
        // A second future_to_publish hook queued the same post twice (posts 12140, 12150).
        add_action(self::CRON_HOOK, [__CLASS__, 'process_queue']);

        add_action('add_meta_boxes', [__CLASS__, 'add_metabox']);
        add_action('save_post', [__CLASS__, 'save_metabox'], 10, 2);

        add_action('admin_post_krv_max_send_test', [__CLASS__, 'handle_send_test']);
        add_action('admin_post_krv_max_run_queue', [__CLASS__, 'handle_run_queue']);
        add_action('admin_post_krv_max_requeue_errors', [__CLASS__, 'handle_requeue_errors']);
        add_action('admin_post_krv_max_send_now', [__CLASS__, 'handle_send_now']);
        add_action('admin_post_krv_max_queue_now', [__CLASS__, 'handle_queue_now']);
        add_action('admin_post_krv_max_queue_all_published', [__CLASS__, 'handle_queue_all_published']);
        add_action('admin_post_krv_max_requeue_published_current_settings', [__CLASS__, 'handle_requeue_published_current_settings']);
        add_action('admin_post_krv_max_worker_enable', [__CLASS__, 'handle_worker_enable']);
        add_action('admin_post_krv_max_worker_disable', [__CLASS__, 'handle_worker_disable']);
        add_action('admin_post_krv_max_clear_logs', [__CLASS__, 'handle_clear_logs']);
        add_action('admin_post_krv_max_dismiss_upgrade_notice', [__CLASS__, 'handle_dismiss_upgrade_notice']);

        // Register row/bulk hooks after all CPTs are registered.
        add_action('init', [__CLASS__, 'register_post_type_hooks'], 20);

        // Shared hosting often lacks MinTsifry CA; inject combined CA for MAX (cURL + Streams).
        add_filter('http_request_args', [__CLASS__, 'filter_http_request_args'], 10, 2);
        // Late priority: other plugins/WP may reset CURLOPT_CAINFO before this.
        add_action('http_api_curl', [__CLASS__, 'inject_ca_bundle'], 9999, 3);
    }

    /**
     * Path to CA bundle for MAX HTTPS: system/WordPress CAs + Russian Trusted Root/Sub.
     *
     * IMPORTANT: CURLOPT_CAINFO / sslcertificates *replace* the trust store.
     * Using only russian-trusted-ca.pem breaks CDN upload hosts (HARICA on mycdn/okcdn).
     */
    private static function ca_bundle_path(): ?string {
        static $resolved = null;
        if ($resolved !== null) {
            return $resolved !== '' ? $resolved : null;
        }

        $russian = self::CA_BUNDLE_FILE;
        if (!is_readable($russian)) {
            $resolved = '';
            return null;
        }

        $base = self::locate_base_ca_bundle();
        if ($base === null) {
            // No system/WP CA file — Russian-only still validates platform-api2.max.ru.
            $resolved = $russian;
            return $resolved;
        }

        $combined = self::build_combined_ca_bundle($base, $russian);
        $resolved = $combined !== null ? $combined : $russian;
        return $resolved;
    }

    /**
     * Prefer WordPress bundled CA, then php.ini / OS defaults.
     */
    private static function locate_base_ca_bundle(): ?string {
        $candidates = [];

        if (defined('ABSPATH') && defined('WPINC')) {
            $candidates[] = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
        }

        foreach (['curl.cainfo', 'openssl.cafile'] as $ini_key) {
            $v = ini_get($ini_key);
            if (is_string($v) && $v !== '') {
                $candidates[] = $v;
            }
        }

        $candidates[] = '/etc/ssl/certs/ca-certificates.crt';
        $candidates[] = '/etc/pki/tls/certs/ca-bundle.crt';
        $candidates[] = '/etc/ssl/cert.pem';

        $russian_real = realpath(self::CA_BUNDLE_FILE) ?: self::CA_BUNDLE_FILE;

        foreach ($candidates as $path) {
            if (!is_string($path) || $path === '' || !is_readable($path)) {
                continue;
            }
            // Never treat our small Russian-only file as the "base" store.
            $real = realpath($path) ?: $path;
            if ($real === $russian_real) {
                continue;
            }
            $size = @filesize($path);
            if ($size !== false && $size > 1000) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Write (or reuse) merged PEM: base CA store + MinTsifry roots.
     * Cached under uploads or system temp so shared hosts do not re-merge every request.
     */
    private static function build_combined_ca_bundle(string $base, string $russian): ?string {
        $base_mtime = (int)@filemtime($base);
        $ru_mtime   = (int)@filemtime($russian);
        $sig        = substr(hash('sha256', $base . '|' . $russian . '|' . $base_mtime . '|' . $ru_mtime), 0, 16);
        $filename   = 'ca-combined-' . $sig . '.pem';

        $dirs = [];
        if (function_exists('wp_upload_dir')) {
            $upload = wp_upload_dir(null, false);
            if (empty($upload['error']) && !empty($upload['basedir'])) {
                $dirs[] = trailingslashit((string)$upload['basedir']) . 'krv-max-autopost';
            }
        }
        if (function_exists('get_temp_dir')) {
            $dirs[] = trailingslashit(get_temp_dir()) . 'krv-max-autopost';
        }
        $dirs[] = trailingslashit(sys_get_temp_dir()) . 'krv-max-autopost';

        foreach ($dirs as $dir) {
            $target = trailingslashit($dir) . $filename;
            if (is_readable($target)) {
                $tsize = (int)@filesize($target);
                $bsize = (int)@filesize($base);
                if ($tsize > $bsize) {
                    return $target;
                }
            }

            // Local PEM cache. WP_Filesystem may ask for FTP credentials and cannot run here.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                continue;
            }

            $base_data = @file_get_contents($base);
            $ru_data   = @file_get_contents($russian);
            if ($base_data === false || $ru_data === false || $base_data === '' || $ru_data === '') {
                continue;
            }

            $payload = rtrim($base_data) . "\n\n" . trim($ru_data) . "\n";
            $tmp     = $target . '.tmp.' . getmypid();
            if (@file_put_contents($tmp, $payload, LOCK_EX) === false) {
                wp_delete_file($tmp);
                continue;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
            if (!@rename($tmp, $target)) {
                wp_delete_file($target);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
                if (!@rename($tmp, $target)) {
                    wp_delete_file($tmp);
                    continue;
                }
            }

            return is_readable($target) ? $target : null;
        }

        return null;
    }

    /**
     * Attach combined CA for wp_remote_* (cURL + Streams transports).
     *
     * @param array  $args
     * @param string $url
     * @return array
     */
    public static function filter_http_request_args($args, $url) {
        if (!is_array($args)) {
            return $args;
        }
        if (!self::url_needs_max_ca((string)$url)) {
            return $args;
        }
        $ca = self::ca_bundle_path();
        if ($ca) {
            $args['sslcertificates'] = $ca;
        }
        return $args;
    }

    public static function inject_ca_bundle($handle, $parsed_args, $url): void {
        if (!is_resource($handle) && !($handle instanceof \CurlHandle)) {
            return;
        }
        if (!self::url_needs_max_ca((string)$url)) {
            return;
        }
        $ca = self::ca_bundle_path();
        if ($ca) {
            // http_api_curl passes a cURL handle. CAINFO has to be set on that handle.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
            curl_setopt($handle, CURLOPT_CAINFO, $ca);
        }
    }

    /** True for MAX API and known MAX/VK media hosts used in upload step2. */
    private static function url_needs_max_ca(string $url): bool {
        if ($url === '') {
            return false;
        }
        $host = strtolower((string)(wp_parse_url($url, PHP_URL_HOST) ?: ''));
        if ($host === '') {
            return str_contains($url, 'max.ru');
        }
        $suffixes = [
            'max.ru',
            'oneme.ru',
            'okcdn.ru',
            'mycdn.me',
            'vkuserphoto.ru',
            'userapi.com',
        ];
        foreach ($suffixes as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Merge CA path into wp_remote_* $args (explicit, in addition to global filter).
     *
     * @param array $args
     * @return array
     */
    private static function with_ssl_ca(array $args): array {
        $ca = self::ca_bundle_path();
        if ($ca) {
            $args['sslcertificates'] = $ca;
        }
        return $args;
    }

    private static function init_update_checker(): void {
        if (!class_exists('KRV_MAX_GitHub_Updater')) return;
        KRV_MAX_GitHub_Updater::init(self::UPDATE_REPO_URL, __FILE__, 'max-autopost');
    }

    public static function register_post_type_hooks(): void {
        static $registered = false;
        if ($registered) return;

        foreach (self::supported_post_types() as $post_type) {
            add_filter($post_type . '_row_actions', [__CLASS__, 'row_action'], 10, 2);
            add_filter('bulk_actions-edit-' . $post_type, [__CLASS__, 'bulk_action']);
            add_filter('handle_bulk_actions-edit-' . $post_type, [__CLASS__, 'handle_bulk'], 10, 3);
        }

        $registered = true;
    }

    public static function activate(): void {
        self::ensure_cron_scheduled();

        // Fresh install only. Reactivation must not disable the worker or rotate the queue stamp.
        $fresh = get_option(self::VER_OPT, null) === false
            && get_option(self::INSTALL_STAMP_OPT, null) === false
            && get_option(self::WORKER_ENABLED_OPT, null) === false
            && get_option(self::CUTOFF_OPT, null) === false;
        if (!$fresh) {
            return;
        }

        update_option(self::VER_OPT, self::VERSION, false);
        update_option(self::CUTOFF_OPT, time(), false);
        update_option(self::INSTALL_STAMP_OPT, self::new_install_stamp(), false);
        update_option(self::WORKER_ENABLED_OPT, 0, false);
        update_option(self::UPGRADE_NOTICE_OPT, self::VERSION, false);
    }

    public static function deactivate(): void {
        $ts = wp_next_scheduled(self::CRON_HOOK);
        if ($ts) wp_unschedule_event($ts, self::CRON_HOOK);
        // Clear pending single-events for this hook.
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    /* ================= SETTINGS ================= */


    private static function maybe_handle_upgrade(): void {
        $stored = (string)get_option(self::VER_OPT, '');
        if ($stored === self::VERSION) {
            return;
        }

        $stamp_exists = get_option(self::INSTALL_STAMP_OPT, null) !== false;
        $worker_exists = get_option(self::WORKER_ENABLED_OPT, null) !== false;
        $cutoff_exists = get_option(self::CUTOFF_OPT, null) !== false;
        $is_upgrade = ($stored !== '' || $stamp_exists || $worker_exists || $cutoff_exists);

        // Fill gaps for a fresh load. Never rotate values an existing install already has.
        if (!$cutoff_exists) {
            update_option(self::CUTOFF_OPT, time(), false);
        }
        if (!$stamp_exists) {
            update_option(self::INSTALL_STAMP_OPT, self::new_install_stamp(), false);
        }
        if (!$worker_exists) {
            update_option(self::WORKER_ENABLED_OPT, 0, false);
        }

        update_option(self::VER_OPT, self::VERSION, false);

        if ($is_upgrade && $stored !== '' && $stored !== self::VERSION) {
            update_option(self::UPGRADE_NOTICE_OPT, self::VERSION . '|' . $stored, false);
            self::migrate_queue_on_upgrade();
        } elseif (!$is_upgrade) {
            update_option(self::UPGRADE_NOTICE_OPT, self::VERSION, false);
        }

        // Drop leftover single-event spam from older versions, then keep one recurring event.
        wp_clear_scheduled_hook(self::CRON_HOOK);
        self::ensure_cron_scheduled();
    }

    private static function ensure_cron_scheduled(): void {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, self::CRON_SCHEDULE, self::CRON_HOOK);
        }
    }

    private static function new_install_stamp(): string {
        return wp_generate_uuid4() . '-' . (string)time();
    }

    private static function is_worker_enabled(): bool {
        return (int)get_option(self::WORKER_ENABLED_OPT, 0) === 1;
    }

    private static function current_install_stamp(): string {
        $stamp = (string)get_option(self::INSTALL_STAMP_OPT, '');
        if ($stamp !== '') {
            return $stamp;
        }

        $stamp = self::new_install_stamp();
        update_option(self::INSTALL_STAMP_OPT, $stamp, false);
        return $stamp;
    }

    /**
     * Days after which a still-queued post is failed on upgrade.
     * Filter: krv_max_autopost_stale_queue_days.
     */
    private static function stale_queue_seconds(): int {
        $days = (int) apply_filters('krv_max_autopost_stale_queue_days', self::STALE_QUEUE_DAYS_DEFAULT);
        if ($days < 1) {
            $days = 1;
        }
        if ($days > 3650) {
            $days = 3650;
        }
        return $days * (int) DAY_IN_SECONDS;
    }

    /**
     * Upgrade migration.
     * - sent / partial_success are not queried and their meta is not written.
     * - queued older than the stale threshold becomes error.
     * - queued younger than that, but carrying an old stamp or queued_at below cutoff, is restamped and kept.
     *
     * Filter krv_max_autopost_upgrade_queue_ids (int[]|null) limits the scan. Null means every queued post.
     */
    private static function migrate_queue_on_upgrade(): void {
        $ids = self::queued_post_ids_for_upgrade();
        $stamp = (string) get_option(self::INSTALL_STAMP_OPT, '');
        if ($stamp === '') {
            $stamp = self::current_install_stamp();
        }
        $cutoff = (int) get_option(self::CUTOFF_OPT, 0);
        $threshold = time() - self::stale_queue_seconds();

        foreach ($ids as $post_id) {
            $status = (string) get_post_meta($post_id, self::META_STATUS, true);
            if ($status !== 'queued') {
                continue;
            }

            $queued_raw = get_post_meta($post_id, self::META_QUEUEDAT, true);
            $has_queued_at = $queued_raw !== '' && $queued_raw !== false && $queued_raw !== null;
            $queued_at = $has_queued_at ? (int) $queued_raw : 0;

            if ($has_queued_at && $queued_at > 0 && $queued_at < $threshold) {
                self::quarantine_queued_post($post_id);
                continue;
            }

            $qstamp = (string) get_post_meta($post_id, self::META_QSTAMP, true);
            $below_cutoff = $cutoff > 0 && $has_queued_at && $queued_at < $cutoff;
            $needs_restamp = ($qstamp !== $stamp) || $below_cutoff || !$has_queued_at;
            if (!$needs_restamp) {
                continue;
            }

            update_post_meta($post_id, self::META_QSTAMP, $stamp);
            if (!$has_queued_at) {
                update_post_meta($post_id, self::META_QUEUEDAT, $cutoff > 0 ? $cutoff : time());
            } elseif ($below_cutoff) {
                // Keep the post eligible: process_queue requires queued_at >= cutoff.
                update_post_meta($post_id, self::META_QUEUEDAT, $cutoff);
            }
        }

        self::clear_queue_count_cache();
    }

    /**
     * @return int[]
     */
    private static function queued_post_ids_for_upgrade(): array {
        global $wpdb;

        $ids = [];
        $page_size = 500;
        $offset = 0;
        while ($offset < 20 * $page_size) {
            // Not WP_Query: that scan needed suppress_filters, which Plugin Check rejects, and pre_get_posts must not hide queued posts.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT pm.post_id
                 FROM {$wpdb->postmeta} pm
                 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                 WHERE pm.meta_key = %s AND pm.meta_value = %s
                 ORDER BY pm.post_id ASC
                 LIMIT %d OFFSET %d",
                self::META_STATUS,
                'queued',
                $page_size,
                $offset
            ));
            if (!is_array($rows) || $rows === []) {
                break;
            }
            foreach ($rows as $post_id) {
                $ids[] = (int) $post_id;
            }
            if (count($rows) < $page_size) {
                break;
            }
            $offset += $page_size;
        }

        $only = apply_filters('krv_max_autopost_upgrade_queue_ids', null);
        if (is_array($only)) {
            $allow = array_fill_keys(array_map('intval', $only), true);
            $ids = array_values(array_filter($ids, static function (int $id) use ($allow): bool {
                return isset($allow[$id]);
            }));
        }

        return $ids;
    }

    /**
     * Fail one queued post that waited longer than the stale threshold.
     * Does not read or write sent hash / target results.
     */
    private static function quarantine_queued_post(int $post_id): void {
        $status = (string) get_post_meta($post_id, self::META_STATUS, true);
        if ($status !== 'queued') {
            return;
        }
        update_post_meta($post_id, self::META_STATUS, 'error');
        update_post_meta(
            $post_id,
            self::META_ERROR,
            'Старая очередь заблокирована: пост ждал дольше допустимого срока. Поставьте пост в очередь вручную.'
        );
        update_post_meta($post_id, self::META_NEXTTRY, 0);
        delete_post_meta($post_id, self::META_QSTAMP);
    }


    private static function defaults(): array {
        return [
            'token'         => '',
            'chat_id'       => '',
            'additional_chat_ids' => '',
            'include_image' => 1,
            'image_source_mode' => 'post_or_site',
            'add_button'    => 1,
            'button_text'   => 'Читать',
            'add_subscribe_button' => 0,
            'subscribe_button_text' => 'Подписаться',
            'subscribe_button_url'  => '',
            'max_text_limit' => self::MAX_TEXT,
            'message_format' => 'plain_text',
            'bold_title' => 1,
            'append_in_limit' => 1,
            'post_append_text' => '',
            'publish_custom_fields' => 0,
            'enabled_post_types'    => ['post'],
            'custom_fields_map'     => '',
            'notify'        => 1,
            'debug'         => 0,
            'enable_worker_after_test' => 0,
            'batch_per_run' => self::BATCH_LIMIT,
            'send_interval_sec' => 3,
        ];
    }

    private static function get_settings(): array {
        $raw = get_option(self::OPT, []);
        $raw = is_array($raw) ? $raw : [];
        return wp_parse_args($raw, self::defaults());
    }

    public static function register_settings(): void {
        register_setting(self::OPT, self::OPT, [
            'type'              => 'array',
            'sanitize_callback' => [__CLASS__, 'sanitize_settings'],
            'default'           => self::defaults(),
            'capability'        => 'manage_options',
        ]);
    }

    public static function sanitize_settings($in): array {
        $d = self::defaults();
        $in = is_array($in) ? $in : [];
        $prev = get_option(self::OPT, []);
        $prev = is_array($prev) ? $prev : [];

        $out = [];
        // Empty token field = keep previously saved token (so password field can stay blank).
        $token_in = isset($in['token']) ? self::sanitize_token_value((string)$in['token']) : '';
        if ($token_in === '' || $token_in === '********') {
            $out['token'] = self::sanitize_token_value((string)($prev['token'] ?? $d['token']));
        } else {
            $out['token'] = $token_in;
        }
        $out['chat_id'] = self::sanitize_chat_id(isset($in['chat_id']) ? (string)$in['chat_id'] : $d['chat_id']);
        $out['additional_chat_ids'] = self::normalize_chat_ids_text(isset($in['additional_chat_ids']) ? (string)$in['additional_chat_ids'] : $d['additional_chat_ids']);

        $out['include_image'] = !empty($in['include_image']) ? 1 : 0;

        $mode = isset($in['image_source_mode']) ? sanitize_key((string)$in['image_source_mode']) : (string)$d['image_source_mode'];
        $out['image_source_mode'] = self::normalize_image_source_mode($mode);

        $out['add_button']    = !empty($in['add_button']) ? 1 : 0;

        $out['button_text'] = isset($in['button_text']) ? sanitize_text_field((string)$in['button_text']) : $d['button_text'];
        if ($out['button_text'] === '') $out['button_text'] = $d['button_text'];
        $out['add_subscribe_button'] = !empty($in['add_subscribe_button']) ? 1 : 0;
        $out['subscribe_button_text'] = isset($in['subscribe_button_text']) ? sanitize_text_field((string)$in['subscribe_button_text']) : $d['subscribe_button_text'];
        if ($out['subscribe_button_text'] === '') $out['subscribe_button_text'] = $d['subscribe_button_text'];
        $out['subscribe_button_url'] = isset($in['subscribe_button_url']) ? self::sanitize_http_url((string)$in['subscribe_button_url']) : $d['subscribe_button_url'];

        $text_limit = isset($in['max_text_limit']) ? (int)$in['max_text_limit'] : (int)$d['max_text_limit'];
        $out['max_text_limit'] = self::normalize_text_limit($text_limit);
        $format = isset($in['message_format']) ? sanitize_key((string)$in['message_format']) : (string)$d['message_format'];
        $out['message_format'] = self::normalize_message_format($format);
        $out['bold_title'] = !empty($in['bold_title']) ? 1 : 0;
        $out['append_in_limit'] = !empty($in['append_in_limit']) ? 1 : 0;
        $append_raw = isset($in['post_append_text']) ? (string)$in['post_append_text'] : $d['post_append_text'];
        $out['post_append_text'] = trim((string)wp_kses($append_raw, self::append_allowed_html_tags()));

        $out['publish_custom_fields'] = !empty($in['publish_custom_fields']) ? 1 : 0;

        $types_in = isset($in['enabled_post_types']) && is_array($in['enabled_post_types']) ? $in['enabled_post_types'] : [];
        $types = array_values(array_unique(array_filter(array_map(static fn($k) => sanitize_key((string)$k), $types_in))));

        $allowed = array_keys(self::available_post_types());
        $types = array_values(array_intersect($types, $allowed));
        if (empty($types)) $types = ['post'];
        $out['enabled_post_types'] = $types;

        $out['custom_fields_map'] = isset($in['custom_fields_map']) ? sanitize_textarea_field((string)$in['custom_fields_map']) : $d['custom_fields_map'];

        $out['notify'] = !empty($in['notify']) ? 1 : 0;
        $out['debug']  = !empty($in['debug']) ? 1 : 0;
        $out['enable_worker_after_test'] = !empty($in['enable_worker_after_test']) ? 1 : 0;

        $batch_source = isset($in['batch_per_run'])
            ? (int) $in['batch_per_run']
            : (int) ($prev['batch_per_run'] ?? $d['batch_per_run']);
        $out['batch_per_run'] = max(1, min(self::BATCH_PER_RUN_MAX, $batch_source));

        $interval_source = isset($in['send_interval_sec'])
            ? (int) $in['send_interval_sec']
            : (int) ($prev['send_interval_sec'] ?? $d['send_interval_sec']);
        $out['send_interval_sec'] = max(0, min(60, $interval_source));

        return $out;
    }

    private static function sanitize_token_value(string $token): string {
        $token = preg_replace('/[\x00-\x1F\x7F]+/u', '', $token);
        return trim((string)$token);
    }

    private static function sanitize_http_url(string $url): string {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $url = esc_url_raw($url, ['http', 'https']);
        if ($url === '') {
            return '';
        }

        $scheme = strtolower((string)(wp_parse_url($url, PHP_URL_SCHEME) ?: ''));
        return in_array($scheme, ['http', 'https'], true) ? $url : '';
    }

    private static function token(array $s): string {
        if (defined('KRV_MAX_TOKEN') && is_string(KRV_MAX_TOKEN) && trim(KRV_MAX_TOKEN) !== '') {
            return self::sanitize_token_value((string)KRV_MAX_TOKEN);
        }
        return self::sanitize_token_value((string)$s['token']);
    }

    private static function chat_id(array $s): string {
        if (defined('KRV_MAX_CHAT_ID') && is_string(KRV_MAX_CHAT_ID) && trim(KRV_MAX_CHAT_ID) !== '') {
            return self::sanitize_chat_id((string)KRV_MAX_CHAT_ID);
        }
        return self::sanitize_chat_id((string)$s['chat_id']);
    }

    private static function target_chat_ids(array $s): array {
        $targets = [];

        $primary = self::chat_id($s);
        if ($primary !== '') {
            $targets[] = $primary;
        }

        $extra = self::normalize_chat_ids_text((string)($s['additional_chat_ids'] ?? ''));
        if ($extra !== '') {
            foreach (preg_split('/\r\n|\r|\n/', $extra) ?: [] as $row) {
                $id = self::sanitize_chat_id((string)$row);
                if ($id !== '') {
                    $targets[] = $id;
                }
            }
        }

        $targets = array_values(array_unique($targets));
        return array_values(array_filter($targets, static fn($id) => $id !== ''));
    }

    /* ================= ADMIN UI ================= */

    public static function admin_menu(): void {
        add_menu_page('MAX Autopost','MAX Autopost','manage_options','krv-max-autopost',[__CLASS__,'render_page'],'dashicons-megaphone',59);
    }

    /**
     * @param array<int,string> $links
     * @return array<int,string>
     */
    public static function plugin_action_links(array $links): array {
        $settings = '<a href="' . esc_url(admin_url('admin.php?page=krv-max-autopost')) . '">' . esc_html('Настройки') . '</a>';
        array_unshift($links, $settings);
        return $links;
    }

    public static function admin_notices(): void {
        if (!current_user_can('manage_options')) return;

        $msg = get_transient('krv_max_notice');
        if (is_array($msg) && !empty($msg['text'])) {
            $type = in_array(($msg['type'] ?? ''), ['success','error','warning','info'], true) ? $msg['type'] : 'info';
            echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html($msg['text']) . '</p></div>';
            delete_transient('krv_max_notice');
        }

        $upgrade = (string)get_option(self::UPGRADE_NOTICE_OPT, '');
        if ($upgrade !== '') {
            $parts = explode('|', $upgrade, 2);
            $ver = $parts[0] !== '' ? $parts[0] : self::VERSION;
            $dismiss = wp_nonce_url(
                admin_url('admin-post.php?action=krv_max_dismiss_upgrade_notice'),
                'krv_max_dismiss_upgrade_notice'
            );
            $days = (int) apply_filters('krv_max_autopost_stale_queue_days', self::STALE_QUEUE_DAYS_DEFAULT);
            if ($days < 1) {
                $days = 1;
            }
            if ($days > 3650) {
                $days = 3650;
            }
            $from = isset($parts[1]) ? $parts[1] : '';
            echo '<div class="notice notice-info"><p><strong>MAX Autopost '.esc_html($ver).'</strong> — ';
            if ($from !== '') {
                echo 'плагин обновлён с '.esc_html($from).'. ';
                echo 'Автоворкер, stamp очереди и cutoff не сбрасываются. Свежие посты в очереди остаются в очереди. ';
                echo 'В ошибку переводятся только queued, которые ждали дольше '.esc_html((string) $days).' дн. ';
                echo 'Статусы sent и partial_success не меняются. ';
            } else {
                echo 'плагин установлен. Автоворкер выключен, пока вы сами его не включите. Старая очередь не затрагивается. ';
            }
            echo 'Проверьте вкладку <a href="'.esc_url(admin_url('admin.php?page=krv-max-autopost&tab=queue')).'">«Очередь»</a>. ';
            echo '<a href="'.esc_url($dismiss).'">Скрыть</a>.</p></div>';
        }

        $notice_allowed = [
            'div' => ['class' => true],
            'p' => [],
            'strong' => [],
            'a' => ['href' => true, 'class' => true],
        ];
        foreach (self::stuck_queue_notices() as $notice) {
            echo wp_kses($notice, $notice_allowed);
        }
    }

    private static function notice(string $type, string $text): void {
        set_transient('krv_max_notice', ['type'=>$type,'text'=>$text], 60);
    }

    public static function render_page(): void {
        if (!current_user_can('manage_options')) return;

        // Read-only tab switch. The value is constrained to known keys below.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $tab = isset($_GET['tab']) ? sanitize_key((string) wp_unslash($_GET['tab'])) : 'settings';
        $s = self::get_settings();

        echo '<div class="wrap"><h1>MAX Autopost (Free) ' . esc_html(self::VERSION) . '</h1>';
        echo '<h2 class="nav-tab-wrapper">';
        self::tab_link('settings','Настройки',$tab);
        self::tab_link('queue','Очередь',$tab);
        self::tab_link('logs','Логи',$tab);
        self::tab_link('help','Техпомощь',$tab);
        echo '</h2>';

        if ($tab === 'settings') self::tab_settings($s);
        elseif ($tab === 'queue') self::tab_queue();
        elseif ($tab === 'logs') self::tab_logs();
        else self::tab_help($s);

        self::render_support_block();
        echo '</div>';
    }


    private static function render_support_block(): void {
        echo '<hr style="margin:22px 0 16px;">';

        echo '<div style="max-width:980px;background:#fff;border:1px solid #dcdcde;padding:14px;margin-bottom:12px;">';
        echo '<p style="margin:0;font-size:14px;"><strong>Поддержка плагина:</strong> по всем вопросам пишите <a href="mailto:aleksey@krivoshein.site">aleksey@krivoshein.site</a>.</p>';
        echo '</div>';

        echo '<div style="max-width:980px;background:#fff;border:1px solid #c5d9ed;padding:14px;margin-bottom:12px;border-left:4px solid #2271b1;">';
        echo '<p style="margin:0 0 8px;font-size:14px;"><span class="dashicons dashicons-star-filled" style="color:#dba617;vertical-align:text-bottom;"></span> <strong>Нравится плагин?</strong></p>';
        echo '<p style="margin:0 0 10px;font-size:13px;color:#3c434a;">Если MAX Autopost помогает вашему проекту, вы можете отблагодарить, оставив отзыв. Хороший отзыв помогает продвигать продукты и услуги.</p>';
        echo '<p style="margin:0 0 10px;font-size:13px;">';
        echo '<a class="button" style="background:#fff;border-color:#2271b1;color:#2271b1;" href="'.esc_url('https://yandex.ru/maps/org/ip_krivoshein_aleksey_sergeyevich/100156734340/reviews/').'" target="_blank" rel="noopener noreferrer">Оставить отзыв на Яндекс.Картах</a>';
        echo '</p>';
        echo '<p style="margin:0;font-size:12px;color:#646970;">Также вы можете ознакомиться с <a href="'.esc_url('https://krivoshein.site/prays-list/').'" target="_blank" rel="noopener noreferrer">другими услугами</a>.</p>';
        echo '</div>';

        echo '<div style="max-width:980px;background:#fff;border:1px solid #dcdcde;padding:14px;">';
        echo '<p style="margin-top:0;"><strong>Реклама</strong> · партнёрский блок FirstVDS.</p>';
        echo '<p style="margin:0 0 12px;">VPS/VDS-хостинг для сайтов, проектов и серверных задач.</p>';
        echo '<p style="margin:0;"><a class="button button-secondary" target="_blank" rel="noopener noreferrer" href="'.esc_url('https://firstvds.ru/?from=1168822').'">Перейти на FirstVDS</a></p>';
        echo '</div>';
    }

    private static function settings_section(string $title, string $desc = ''): void {
        echo '</tbody></table>';
        echo '<h2 style="margin:22px 0 8px;">'.esc_html($title).'</h2>';
        if ($desc !== '') {
            echo '<p class="description" style="margin-top:0;">'.esc_html($desc).'</p>';
        }
        echo '<table class="form-table" role="presentation"><tbody>';
    }

    private static function tab_link(string $tab, string $label, string $active): void {
        $cls = ($tab === $active) ? 'nav-tab nav-tab-active' : 'nav-tab';
        $url = admin_url('admin.php?page=krv-max-autopost&tab=' . $tab);
        echo '<a class="' . esc_attr($cls) . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
    }

    private static function tab_settings(array $s): void {
        $targets = self::target_chat_ids($s);
        $targets_n = count($targets);
        $token_from_config = defined('KRV_MAX_TOKEN') && is_string(KRV_MAX_TOKEN) && trim(KRV_MAX_TOKEN) !== '';
        $has_saved_token = !$token_from_config && self::sanitize_token_value((string)($s['token'] ?? '')) !== '';

        echo '<form method="post" action="options.php">';
        settings_fields(self::OPT);

        echo '<table class="form-table" role="presentation"><tbody>';

        echo '<tr><th colspan="2" style="padding-bottom:0;"><h2 style="margin:0;">Подключение</h2></th></tr>';

        echo '<tr><th>Token</th><td>';
        if ($token_from_config) {
            echo '<input type="password" class="regular-text" value="" disabled placeholder="Задан в wp-config.php">';
            echo '<p class="description">Используется <code>define(\'KRV_MAX_TOKEN\', \'...\');</code> — это предпочтительный и более безопасный способ.</p>';
        } else {
            echo '<input type="password" class="regular-text" name="'.esc_attr(self::OPT).'[token]" value="" autocomplete="new-password" placeholder="'.esc_attr($has_saved_token ? '•••• сохранён (оставьте пустым, чтобы не менять)' : 'Вставьте token бота').'">';
            echo '<p class="description" style="color:#996800;"><strong>Безопасность:</strong> token в настройках хранится в базе WordPress (таблица options). Это удобно, но при утечке бэкапа/БД ключ скомпрометирован. Надёжнее вынести в <code>wp-config.php</code>: <code>define(\'KRV_MAX_TOKEN\', \'ваш_токен\');</code> — тогда поле в админке можно не заполнять.</p>';
        }
        echo '</td></tr>';

        echo '<tr><th>Основной Chat ID</th><td><input type="text" class="regular-text" name="'.esc_attr(self::OPT).'[chat_id]" value="'.esc_attr($s['chat_id']).'">';
        echo '<p class="description">Можно вынести в wp-config.php: <code>define(\'KRV_MAX_CHAT_ID\', \'...\');</code></p></td></tr>';
        echo '<tr><th>Дополнительные Chat ID</th><td><textarea name="'.esc_attr(self::OPT).'[additional_chat_ids]" class="large-text code" rows="5" placeholder="123456
-100987654
chat_abcd123">'.esc_textarea((string)$s['additional_chat_ids']).'</textarea>';
        echo '<p class="description">По одному ID на строку (каналы и группы). Пустые строки и дубликаты отбрасываются.</p>';
        if ($targets_n > 0) {
            echo '<p class="description"><strong>Целей сейчас: '.esc_html((string)$targets_n).'.</strong>';
            if ($targets_n > 1) {
                echo ' <strong style="color:#b32d2e;">Каждый пост уйдёт в '.esc_html((string)$targets_n).' чата(ов) = до '.esc_html((string)$targets_n).' сообщений в MAX.</strong>';
            }
            echo '</p>';
        } else {
            echo '<p class="description" style="color:#b32d2e;"><strong>Целей: 0.</strong> Укажите основной или дополнительные Chat ID.</p>';
        }
        echo '</td></tr>';

        self::settings_section('Контент и картинка', 'Что попадает в текст сообщения MAX.');

        echo '<tr><th>Картинка</th><td>';
        echo '<label><input type="checkbox" name="'.esc_attr(self::OPT).'[include_image]" value="1" '.checked((int)$s['include_image'],1,false).'> Включить изображение</label>';
        echo '<div style="margin-top:8px;">';
        echo '<label>Источник изображения: ';
        echo '<select name="'.esc_attr(self::OPT).'[image_source_mode]">';
        echo '<option value="post_or_site" '.selected((string)$s['image_source_mode'], 'post_or_site', false).'>Из новости, иначе изображение сайта</option>';
        echo '<option value="post_only" '.selected((string)$s['image_source_mode'], 'post_only', false).'>Только изображение новости (без подмены)</option>';
        echo '<option value="site_only" '.selected((string)$s['image_source_mode'], 'site_only', false).'>Всегда изображение сайта</option>';
        echo '</select>';
        echo '</label>';
        echo '</div>';
        echo '<p class="description">Можно отключить подстановку изображения сайта, если у записи нет своей картинки.</p>';
        echo '</td></tr>';

        self::settings_section('Кнопки', 'Inline-кнопки в сообщении MAX (attachment после картинки).');

        echo '<tr><th>Кнопка «Читать»</th><td>';
        echo '<label><input type="checkbox" name="'.esc_attr(self::OPT).'[add_button]" value="1" '.checked((int)$s['add_button'],1,false).'> Включить кнопку «Читать»</label><br>';
        echo '<input type="text" name="'.esc_attr(self::OPT).'[button_text]" value="'.esc_attr($s['button_text']).'" style="width:220px;">';
        echo '<p class="description">Ссылка ведёт на запись сайта.</p>';
        echo '</td></tr>';
        echo '<tr><th>Кнопка подписки</th><td>';
        echo '<label><input type="checkbox" name="'.esc_attr(self::OPT).'[add_subscribe_button]" value="1" '.checked((int)$s['add_subscribe_button'],1,false).'> Включить кнопку «Подписаться»</label><br>';
        echo '<input type="text" name="'.esc_attr(self::OPT).'[subscribe_button_text]" value="'.esc_attr($s['subscribe_button_text']).'" style="width:220px;" placeholder="Подписаться"> ';
        echo '<input type="url" class="regular-text" name="'.esc_attr(self::OPT).'[subscribe_button_url]" value="'.esc_attr($s['subscribe_button_url']).'" placeholder="https://max.ru/...">';
        echo '<p class="description">Отдельная кнопка. Не связана с «Текстом после записи».</p>';
        echo '</td></tr>';

        self::settings_section('Текст и формат');

        $append_preview = self::get_append_text_variants($s);
        $append_len = mb_strlen((string)$append_preview['plain'], 'UTF-8');
        $limit_ui = self::normalize_text_limit((int)$s['max_text_limit']);
        $append_in_limit_ui = !empty($s['append_in_limit']);
        $sep = ($append_len > 0) ? 2 : 0;
        $main_budget_ui = $append_in_limit_ui
            ? max(0, $limit_ui - $append_len - $sep)
            : $limit_ui;

        echo '<tr><th>Длина текста</th><td>';
        echo '<input type="number" min="'.esc_attr((string)self::MIN_TEXT).'" max="'.esc_attr((string)self::MAX_TEXT).'" step="1" name="'.esc_attr(self::OPT).'[max_text_limit]" value="'.esc_attr((string)(int)$s['max_text_limit']).'" style="width:130px;">';
        echo '<p class="description">Лимит для MAX: от '.esc_html((string)self::MIN_TEXT).' до '.esc_html((string)self::MAX_TEXT).' символов (plain-длина без HTML-тегов).</p>';
        if ($append_len > 0) {
            if ($append_in_limit_ui) {
                echo '<p class="description"><strong>Справка:</strong> подпись ≈ <code>'.esc_html((string)$append_len).'</code>, основной текст ≤ <code>'.esc_html((string)$main_budget_ui).'</code>, <strong>итого ≤ '.esc_html((string)$limit_ui).'</strong>.</p>';
            } else {
                $est = min(self::MAX_TEXT, $limit_ui + $sep + $append_len);
                echo '<p class="description"><strong>Справка:</strong> основной ≤ <code>'.esc_html((string)$limit_ui).'</code> + подпись ≈ <code>'.esc_html((string)$append_len).'</code> → ориентир <code>'.esc_html((string)$est).'</code> (потолок API '.esc_html((string)self::MAX_TEXT).').</p>';
            }
        }
        echo '</td></tr>';

        echo '<tr><th>Формат сообщения</th><td>';
        echo '<select name="'.esc_attr(self::OPT).'[message_format]">';
        echo '<option value="plain_text" '.selected((string)$s['message_format'], 'plain_text', false).'>plain text</option>';
        echo '<option value="formatted" '.selected((string)$s['message_format'], 'formatted', false).'>formatted</option>';
        echo '<option value="excerpt_plain" '.selected((string)$s['message_format'], 'excerpt_plain', false).'>excerpt plain</option>';
        echo '<option value="title_only" '.selected((string)$s['message_format'], 'title_only', false).'>только заголовок</option>';
        echo '</select>';
        echo '<p class="description">plain text — совместимый режим; formatted — HTML; excerpt plain — короткий анонс; <strong>только заголовок</strong> — title + картинка + подпись + кнопки (без текста записи).</p>';
        echo '<label style="display:block;margin-top:8px;"><input type="checkbox" name="'.esc_attr(self::OPT).'[bold_title]" value="1" '.checked((int)($s['bold_title'] ?? 1), 1, false).'> Выделять заголовок поста <strong>жирным</strong></label>';
        echo '<p class="description">В formatted/plain/excerpt/title_only при включённой галочке заголовок уходит как <code>&lt;b&gt;</code> (format=html) с гарантированным отступом от основного текста.</p>';
        echo '</td></tr>';

        echo '<tr><th>Текст после записи</th><td>';
        echo '<textarea name="'.esc_attr(self::OPT).'[post_append_text]" class="large-text code" rows="4" placeholder="<a href=&quot;https://max.ru/...&quot;>Подписаться на канал</a>">'.esc_textarea((string)$s['post_append_text']).'</textarea>';
        echo '<p class="description">Дополнительный текст в конце. В formatted: whitelist <code>a</code>, <code>br</code>, <code>b</code>, <code>strong</code>. В plain/excerpt — plain (ссылки как текст + URL).</p>';
        echo '<label style="display:block;margin-top:8px;"><input type="checkbox" name="'.esc_attr(self::OPT).'[append_in_limit]" value="1" '.checked((int)($s['append_in_limit'] ?? 1), 1, false).'> Учитывать «Текст после записи» в общем лимите сообщения</label>';
        echo '<p class="description"><strong>Вкл:</strong> «Длина текста» = лимит всего сообщения; основной анонс ужимается под подпись. <strong>Выкл:</strong> лимит только на основной текст, подпись добавляется сверху (итог может быть больше, жёсткий потолок '.esc_html((string)self::MAX_TEXT).').</p>';
        echo '</td></tr>';

        $post_types = self::available_post_types();
        $enabled_types = isset($s['enabled_post_types']) && is_array($s['enabled_post_types']) ? $s['enabled_post_types'] : ['post'];

        echo '<tr><th>Типы записей</th><td>';
        echo '<p style="margin-top:0;">Выберите, какие типы записей (включая кастомные) отправлять в MAX:</p>';
        foreach ($post_types as $pt_key => $pt_label) {
            echo '<label style="display:block;margin:0 0 6px;"><input type="checkbox" name="'.esc_attr(self::OPT).'[enabled_post_types][]" value="'.esc_attr($pt_key).'"'.checked(in_array($pt_key, $enabled_types, true), true, false).'> '.esc_html($pt_label).' <code>('.esc_html($pt_key).')</code></label>';
        }
        echo '<p class="description">Если не выбрать ни один тип — будет использоваться <code>post</code>.</p>';
        echo '</td></tr>';

        echo '<tr><th>Кастомные поля</th><td>';
        echo '<label><input type="checkbox" name="'.esc_attr(self::OPT).'[publish_custom_fields]" value="1" '.checked((int)$s['publish_custom_fields'],1,false).'> Публиковать значения выбранных полей</label>';
        echo '<textarea name="'.esc_attr(self::OPT).'[custom_fields_map]" class="large-text code" rows="5" placeholder="price|Цена
sku|Артикул">'.esc_textarea((string)$s['custom_fields_map']).'</textarea>';
        echo '<p class="description">По одному полю на строку: <code>meta_key|Подпись</code> или только <code>meta_key</code>. Непустые значения добавляются в конец текста публикации.</p>';
        echo '</td></tr>';

        self::settings_section('Очередь и отладка');

        $batch_ui = max(1, min(self::BATCH_PER_RUN_MAX, (int) ($s['batch_per_run'] ?? self::BATCH_LIMIT)));
        $interval_ui = max(0, min(60, (int) ($s['send_interval_sec'] ?? 3)));
        echo '<tr><th>Постов за запуск</th><td>';
        echo '<input type="number" min="1" max="'.esc_attr((string) self::BATCH_PER_RUN_MAX).'" step="1" name="'.esc_attr(self::OPT).'[batch_per_run]" value="'.esc_attr((string) $batch_ui).'" style="width:90px;">';
        echo '<p class="description">Сколько постов забирать за один тик крона или кнопку «Запустить очередь сейчас». От 1 до '.esc_html((string) self::BATCH_PER_RUN_MAX).', по умолчанию 1.</p>';
        echo '</td></tr>';
        echo '<tr><th>Пауза между отправками, с</th><td>';
        echo '<input type="number" min="0" max="60" step="1" name="'.esc_attr(self::OPT).'[send_interval_sec]" value="'.esc_attr((string) $interval_ui).'" style="width:90px;">';
        echo '<p class="description">Пауза между постами внутри одного запуска. По умолчанию 3 секунды. Один запуск укладывается примерно в '.esc_html((string) self::RUN_BUDGET_SEC).' секунд.</p>';
        echo '</td></tr>';

        echo '<tr><th>Уведомления MAX</th><td><label><input type="checkbox" name="'.esc_attr(self::OPT).'[notify]" value="1" '.checked((int)$s['notify'],1,false).'> Отправлять с notify (пуш подписчикам)</label>';
        echo '<p class="description">Для <strong>каналов</strong> MAX silent-режим (<code>notify=false</code>) API не принимает — ошибка <code>errors.send-message.channel-notify</code>. Плагин при такой ошибке сам повторит отправку без silent (с уведомлением). Для групп и диалогов silent обычно работает.</p></td></tr>';
        echo '<tr><th>Отладка</th><td><label><input type="checkbox" name="'.esc_attr(self::OPT).'[debug]" value="1" '.checked((int)$s['debug'],1,false).'> Расширенные логи (token/URL маскируются)</label></td></tr>';
        echo '<tr><th>После теста</th><td><label><input type="checkbox" name="'.esc_attr(self::OPT).'[enable_worker_after_test]" value="1" '.checked((int)($s['enable_worker_after_test'] ?? 0),1,false).'> Включить автоворкер только если тест успешен</label>';
        echo '<p class="description">По умолчанию <strong>выкл</strong>: успешный тест больше сам не запускает авторассылку очереди.</p></td></tr>';
        echo '</tbody></table>';

        submit_button('Сохранить');
        echo '</form>';

        echo '<hr><h2>Тест отправки</h2>';
        if ($targets_n > 1) {
            echo '<p class="description" style="color:#b32d2e;">Тест уйдёт в <strong>'.esc_html((string)$targets_n).'</strong> чата(ов).</p>';
        }
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('krv_max_send_test');
        echo '<input type="hidden" name="action" value="krv_max_send_test">';
        submit_button('Отправить тест','secondary','submit',false,['onclick'=>'return confirm('.wp_json_encode('Отправить тестовое сообщение во все настроенные чаты?').');']);
        echo '</form>';
    }

    private static function count_published_supported(): int {
        $q = new WP_Query([
            'post_type' => self::supported_post_types(),
            'post_status' => 'publish',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'no_found_rows' => false,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ]);
        return (int)$q->found_posts;
    }

    private static function queue_status_count(?string $status = null): int {
        $args = [
            'post_type' => self::supported_post_types(),
            'post_status' => 'any',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'no_found_rows' => false,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ];

        if ($status !== null && $status !== '') {
            $args['meta_query'] = [
                ['key' => self::META_STATUS, 'value' => $status],
            ];
            $args['meta_key'] = self::META_STATUS;
        }

        $q = new WP_Query($args);
        $count = (int)$q->found_posts;
        wp_reset_postdata();
        return $count;
    }

    private static function clear_queue_count_cache(): void {
        delete_transient('krv_max_queue_counts');
        delete_transient('krv_max_queue_stuck');
    }

    private static function get_queue_counts(): array {
        $cached = get_transient('krv_max_queue_counts');
        if (is_array($cached)) {
            return $cached;
        }
        $counts = [
            'all' => self::queue_status_count(null),
            'queued' => self::queue_status_count('queued'),
            'error' => self::queue_status_count('error'),
            'partial_success' => self::queue_status_count('partial_success'),
            'sent' => self::queue_status_count('sent'),
        ];
        set_transient('krv_max_queue_counts', $counts, 10);
        return $counts;
    }

    private static function tab_queue(): void {
        $worker_on = self::is_worker_enabled();
        $status_text = $worker_on ? 'ВКЛ' : 'ВЫКЛ';
        $status_color = $worker_on ? '#2e7d32' : '#b71c1c';
        $targets_n = count(self::target_chat_ids(self::get_settings()));
        $pub_count = self::count_published_supported();
        $err_count = self::queue_status_count('error');
        $batch = self::REQUEUE_BATCH;

        // Read-only queue filter.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $status_filter = isset($_GET['qstatus']) ? sanitize_key((string) wp_unslash($_GET['qstatus'])) : 'all';
        if (!in_array($status_filter, ['all', 'queued', 'error', 'partial_success', 'sent'], true)) {
            $status_filter = 'all';
        }

        $per_run = self::batch_per_run();
        $interval = self::send_interval_sec();
        echo '<div style="margin:8px 0 12px;padding:8px 12px;background:#fff;border-left:4px solid '.esc_attr($status_color).';">';
        echo '<strong>Автоворкер:</strong> <span style="color:'.esc_attr($status_color).';font-weight:700;">'.esc_html($status_text).'</span>';
        echo $worker_on
            ? '<span style="margin-left:8px;color:#555;">очередь обрабатывается автоматически (до '.esc_html((string) $per_run).' пост. / тик, пауза '.esc_html((string) $interval).' с).</span>'
            : '<span style="margin-left:8px;color:#555;">автоотправка выключена — только ручной запуск или включение воркера.</span>';
        echo '<br><span class="description">Целей (chat ID): <strong>'.esc_html((string)$targets_n).'</strong>. Опубликовано подходящих записей: <strong>'.esc_html((string)$pub_count).'</strong>. ';
        if ($targets_n > 1) {
            echo '1 пост → до <strong>'.esc_html((string)$targets_n).'</strong> сообщений в MAX.';
        }
        echo '</span></div>';

        echo '<div style="display:flex;gap:12px;flex-wrap:wrap;margin:12px 0;">';

        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('krv_max_run_queue');
        echo '<input type="hidden" name="action" value="krv_max_run_queue">';
        submit_button('Запустить очередь сейчас','secondary','submit',false);
        echo '</form>';

        if ($worker_on) {
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
            wp_nonce_field('krv_max_worker_disable');
            echo '<input type="hidden" name="action" value="krv_max_worker_disable">';
            submit_button('Выключить автоворкер','secondary','submit',false);
            echo '</form>';
        } else {
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
            wp_nonce_field('krv_max_worker_enable');
            echo '<input type="hidden" name="action" value="krv_max_worker_enable">';
            submit_button('Включить автоворкер','secondary','submit',false);
            echo '</form>';
        }

        echo '<p class="description" style="margin:6px 0 0;flex-basis:100%;">Сохранение Token/Chat ID не гоняет старую очередь. Ручной запуск берёт до '.esc_html((string) $per_run).' постов с паузой '.esc_html((string) $interval).' с. Массовые кнопки ниже берут пачками по '.esc_html((string)$batch).' постов. sent и partial_success в эти пачки не попадают, пока это не включено отдельно в «Переочереди».</p>';

        $confirm_err = 'Вернуть в очередь ошибочные посты ('.(int)$err_count.')? Целей: '.(int)$targets_n.'.';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('krv_max_requeue_errors');
        echo '<input type="hidden" name="action" value="krv_max_requeue_errors">';
        submit_button('Вернуть ошибки в очередь','secondary','submit',false,['onclick'=>'return confirm('.wp_json_encode($confirm_err).');']);
        echo '</form>';

        $confirm_all = 'Поставить в очередь до '.$batch.' опубликованных без статуса sent, partial_success и queued (из '.(int)$pub_count.' опубликованных)? Целей: '.(int)$targets_n.'. Уже отправленные не входят. Повторите кнопку для следующей пачки.';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('krv_max_queue_all_published');
        echo '<input type="hidden" name="action" value="krv_max_queue_all_published">';
        submit_button('В очередь: published (пачка '.$batch.')','secondary','submit',false,['onclick'=>'return confirm('.wp_json_encode($confirm_all).');']);
        echo '</form>';

        $preview_url = add_query_arg([
            'page' => 'krv-max-autopost',
            'tab' => 'queue',
            'requeue_preview' => '1',
        ], admin_url('admin.php'));
        echo '<a class="button" href="'.esc_url($preview_url).'">Переочередь published: сначала просмотр</a>';
        echo '</div>';

        // Read-only preview flag. The execute action has its own nonce.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!empty($_GET['requeue_preview'])) {
            self::render_requeue_preview($targets_n);
        }

        echo '<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:8px 0 12px;">';
        echo '<strong>Фильтр очереди:</strong>';
        foreach (['all' => 'Все', 'queued' => 'В очереди', 'error' => 'Ошибка', 'partial_success' => 'Частично', 'sent' => 'Отправлено'] as $key => $label) {
            $url = add_query_arg([
                'page' => 'krv-max-autopost',
                'tab' => 'queue',
                'qstatus' => $key,
            ], admin_url('admin.php'));
            $cls = $status_filter === $key ? 'button button-primary' : 'button';
            echo '<a class="'.esc_attr($cls).'" href="'.esc_url($url).'">'.esc_html($label).'</a>';
        }
        echo '</div>';

        $counts = self::get_queue_counts();

        echo '<div style="display:flex;gap:8px;flex-wrap:wrap;margin:6px 0 14px;">';
        foreach (['all' => 'Все', 'queued' => 'В очереди', 'error' => 'Ошибка', 'partial_success' => 'Частично', 'sent' => 'Отправлено'] as $key => $label) {
            $url = add_query_arg([
                'page' => 'krv-max-autopost',
                'tab' => 'queue',
                'qstatus' => $key,
            ], admin_url('admin.php'));
            $border = $status_filter === $key ? '#2271b1' : '#dcdcde';
            echo '<a href="'.esc_url($url).'" style="text-decoration:none;background:#fff;border:1px solid '.esc_attr($border).';border-radius:6px;padding:8px 10px;min-width:90px;display:inline-block;">';
            echo '<div style="font-size:12px;color:#646970;">'.esc_html($label).'</div>';
            echo '<div style="font-size:18px;font-weight:700;color:#1d2327;">'.esc_html((string)($counts[$key] ?? 0)).'</div>';
            echo '</a>';
        }
        echo '</div>';

        $query_args = [
            'post_type'=>self::supported_post_types(),
            'post_status'=>'any',
            'posts_per_page'=>50,
            'orderby'=>'date',
            'order'=>'DESC',
        ];

        if ($status_filter !== 'all') {
            $query_args['meta_query'] = [
                ['key'=>self::META_STATUS, 'value'=>$status_filter],
            ];
            $query_args['meta_key'] = self::META_STATUS;
        }

        $q = new WP_Query($query_args);

        echo '<table class="widefat striped"><thead><tr><th>Пост</th><th>Тип</th><th>Статус</th><th>Попытки</th><th>Next try</th><th>Результат по целям</th><th>Ошибка</th><th>Действия</th></tr></thead><tbody>';
        if ($q->have_posts()) {
            while ($q->have_posts()) {
                $q->the_post();
                $id = get_the_ID();
                $st  = (string)get_post_meta($id,self::META_STATUS,true);
                $att = (int)get_post_meta($id,self::META_ATTEMPTS,true);
                $nt  = (int)get_post_meta($id,self::META_NEXTTRY,true);
                $err = (string)get_post_meta($id,self::META_ERROR,true);
                $results = get_post_meta($id, self::META_TARGET_RESULTS, true);
                $targets_summary = self::target_results_summary($results);

                echo '<tr>';
                echo '<td><a href="'.esc_url(get_edit_post_link($id)).'">'.esc_html(get_the_title()).'</a></td>';
                echo '<td>'.esc_html(get_post_type($id) ?: '-').'</td>';
                echo '<td>'.esc_html($st ?: '-').'</td>';
                echo '<td>'.esc_html((string)$att).'</td>';
                echo '<td>'.esc_html($nt ? wp_date('Y-m-d H:i:s',$nt) : '-').'</td>';
                echo '<td title="'.esc_attr($targets_summary).'" style="max-width:420px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">'.esc_html($targets_summary).'</td>';
                echo '<td title="'.esc_attr($err).'" style="max-width:520px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">'.esc_html($err).'</td>';

                echo '<td style="white-space:nowrap;">';
                echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:inline;">';
                wp_nonce_field('krv_max_send_now_'.(int)$id);
                echo '<input type="hidden" name="action" value="krv_max_send_now">';
                echo '<input type="hidden" name="post_id" value="'.esc_attr((string)(int)$id).'">';
                echo '<button type="submit" class="button button-small">Отправить</button></form> ';
                echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:inline;">';
                wp_nonce_field('krv_max_queue_now_'.(int)$id);
                echo '<input type="hidden" name="action" value="krv_max_queue_now">';
                echo '<input type="hidden" name="post_id" value="'.esc_attr((string)(int)$id).'">';
                echo '<button type="submit" class="button button-small">В очередь</button></form>';
                echo '</td>';
                echo '</tr>';
            }
            wp_reset_postdata();
        } else {
            echo '<tr><td colspan="8">Очередь пуста.</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function tab_logs(): void {
        $logs = get_option(self::LOG_OPT, []);
        $logs = is_array($logs) ? $logs : [];

        echo '<h2>Логи</h2>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin:0 0 12px;">';
        wp_nonce_field('krv_max_clear_logs');
        echo '<input type="hidden" name="action" value="krv_max_clear_logs">';
        submit_button('Очистить логи','secondary','submit',false,['onclick'=>"return confirm('Очистить все логи плагина?');"]);
        echo '</form>';
        echo '<table class="widefat striped"><thead><tr><th>Время</th><th>Пост</th><th>Шаг</th><th>HTTP</th><th>Сообщение</th></tr></thead><tbody>';
        if (!empty($logs)) {
            foreach ($logs as $row) {
                $t = (int)($row['time'] ?? 0);
                $pid = (int)($row['post_id'] ?? 0);
                $step = (string)($row['step'] ?? '');
                $http = (string)($row['http'] ?? '');
                $msg = (string)($row['msg'] ?? '');

                echo '<tr>';
                echo '<td>'.esc_html($t ? wp_date('Y-m-d H:i:s',$t) : '-').'</td>';
                echo '<td>'.esc_html((string)$pid).'</td>';
                echo '<td>'.esc_html($step).'</td>';
                echo '<td>'.esc_html($http).'</td>';
                echo '<td title="'.esc_attr($msg).'" style="max-width:760px;word-break:break-word;">'.esc_html($msg).'</td>';
                echo '</tr>';
            }
        } else {
            echo '<tr><td colspan="5">Логи пустые.</td></tr>';
        }
        echo '</tbody></table>';
    }


    private static function tab_help(array $s): void {
        echo '<div style="max-width:980px;background:#fff;border:1px solid #dcdcde;padding:16px;margin-top:14px;">';
        echo '<h2 style="margin-top:0;">Как получить Token и Chat ID для MAX</h2>';
        echo '<ol style="line-height:1.6;">';
        echo '<li>Создайте чат-бота в MAX для партнёров (раздел <strong>Чат-бот и мини-приложение</strong>).</li>';
        echo '<li>В разделе <strong>Интеграция</strong> получите токен. Безопаснее: <code>define(\'KRV_MAX_TOKEN\', \'...\');</code> в <code>wp-config.php</code>. В админке token хранится в БД — удобно, но менее безопасно при утечке бэкапа.</li>';
        echo '<li>Добавьте бота в нужную группу/канал в MAX, где будут публикации.</li>';
        echo '<li>Отправьте любое сообщение в эту группу (чтобы чат появился в списке API).</li>';
        echo '<li>Chat ID скопируйте из клиента MAX (канал/группа → сведения). У каналов ID обычно отрицательный.</li>';
        echo '</ol>';
        echo '<p><strong>Теперь плагин поддерживает отправку:</strong> в канал, в группу/групповой чат и одновременно в несколько каналов/групп.</p>';
        echo '<p><strong>Формат дополнительных Chat ID:</strong> по одному значению на строку (например: <code>123456</code>, <code>-100987654</code>, <code>chat_abcd123</code>).</p>';
        echo '<p><strong>Важно:</strong> Chat ID должен быть числом. Username бота (@id…_bot) в поле Chat ID даёт HTTP 400. У каналов часто минус в начале.</p>';

        echo '<h3>API MAX (с 19 июля 2026)</h3>';
        echo '<p>Плагин обращается к <code>'.esc_html(self::api_base()).'</code> (миграция с <code>platform-api.max.ru</code>).</p>';
        echo '<p><strong>SSL / сертификат Минцифры:</strong> <code>platform-api2.max.ru</code> выдан Russian Trusted CA. Плагин сам подмешивает корневые CA Минцифры к системному/WordPress CA-bundle — на shared-хостинге обычно <em>ничего ставить не нужно</em>.</p>';
        echo '<p>Если SSL всё равно падает (редко: open_basedir / нет прав писать temp / старый OpenSSL) — попросите хостинг добавить сертификаты с <a href="https://www.gosuslugi.ru/crt" target="_blank" rel="noopener noreferrer">gosuslugi.ru/crt</a> в системное хранилище CA.</p>';

        $token = self::token($s);
        if ($token === '') {
            echo '<div class="notice notice-warning inline"><p>Сначала укажите Token на вкладке «Настройки», затем вернитесь сюда.</p></div>';
        } else {
            $res = self::get_discovered_chats_cached($token);
            if (!empty($res['unavailable']) || !empty($res['notice'])) {
                echo '<div class="notice notice-info inline"><p>'.esc_html((string)($res['notice'] !== '' ? $res['notice'] : 'Список чатов через API больше недоступен. Скопируйте Chat ID из клиента MAX.')).'</p></div>';
            } elseif (!empty($res['error'])) {
                echo '<div class="notice notice-error inline"><p>Не удалось получить чаты: '.esc_html((string)$res['error']).'</p></div>';
            } else {
                $items = $res['items'] ?? [];
                if (!empty($items)) {
                    echo '<h3>Найденные Chat ID</h3>';
                    echo '<table class="widefat striped" style="max-width:940px;"><thead><tr><th>Chat ID</th><th>Название</th><th>Тип</th></tr></thead><tbody>';
                    foreach ($items as $it) {
                        echo '<tr>';
                        echo '<td><code>'.esc_html((string)($it['id'] ?? '')).'</code></td>';
                        echo '<td>'.esc_html((string)($it['title'] ?? '-')).'</td>';
                        echo '<td>'.esc_html((string)($it['type'] ?? '-')).'</td>';
                        echo '</tr>';
                    }
                    echo '</tbody></table>';
                } else {
                    echo '<div class="notice notice-info inline"><p>Чаты не найдены. Скопируйте Chat ID из клиента MAX.</p></div>';
                }
            }
        }

        echo '<h3>Контакты</h3>';
        echo '<p>По всем вопросам: <a href="mailto:aleksey@krivoshein.site">aleksey@krivoshein.site</a>.</p>';
        echo '<p><a class="button button-primary" target="_blank" rel="noopener noreferrer" href="'.esc_url(self::GITHUB_REPO_URL).'">Оставить звезду на GitHub</a></p>';
        echo '<p class="description" style="margin-top:0;">Откроется страница репозитория — нажмите кнопку <strong>Star</strong> справа сверху.</p>';
        echo '</div>';
    }

    /* ================= METABOX ================= */

    public static function add_metabox(): void {
        foreach (self::supported_post_types() as $post_type) {
            add_meta_box('krv_max_box','MAX Autopost',[__CLASS__,'render_metabox'],$post_type,'side');
        }
    }

    public static function render_metabox(WP_Post $post): void {
        if (!current_user_can('edit_post', $post->ID)) return;

        wp_nonce_field('krv_max_metabox','krv_max_metabox_nonce');

        $disable = (int)get_post_meta($post->ID,self::META_DISABLE,true);
        $override = (string)get_post_meta($post->ID,self::META_OVERRIDE,true);
        $status = (string)get_post_meta($post->ID, self::META_STATUS, true);
        $err = (string)get_post_meta($post->ID, self::META_ERROR, true);
        $targets = get_post_meta($post->ID, self::META_TARGET_RESULTS, true);
        $targets_summary = '';
        if (is_array($targets) && !empty($targets)) {
            $bits = [];
            foreach ($targets as $row) {
                if (!is_array($row)) continue;
                $bits[] = (string)($row['chat_id'] ?? '?') . ':' . (string)($row['status'] ?? '?');
            }
            $targets_summary = implode('; ', $bits);
        }

        $status_labels = [
            'queued' => 'В очереди',
            'sent' => 'Отправлено',
            'error' => 'Ошибка',
            'partial_success' => 'Частично',
        ];
        $status_label = $status_labels[$status] ?? ($status !== '' ? $status : '—');

        echo '<p><strong>Статус MAX:</strong> '.esc_html($status_label).'</p>';
        if ($targets_summary !== '') {
            echo '<p class="description" style="margin-top:0;" title="'.esc_attr($targets_summary).'">Цели: '.esc_html(mb_strlen($targets_summary) > 120 ? mb_substr($targets_summary, 0, 120).'…' : $targets_summary).'</p>';
        }
        if ($err !== '') {
            echo '<p class="description" style="color:#b32d2e;margin-top:0;" title="'.esc_attr($err).'">'.esc_html(mb_strlen($err) > 160 ? mb_substr($err, 0, 160).'…' : $err).'</p>';
        }

        echo '<p><label><input type="checkbox" name="krv_max_disable" value="1" '.checked($disable,1,false).'> Не отправлять в MAX</label></p>';
        echo '<p><strong>Свой текст (override)</strong>:</p>';
        echo '<textarea name="krv_max_override" class="widefat" style="min-height:80px;">'.esc_textarea($override).'</textarea>';

        // NEVER nest <form> here: the post editor is already a form.
        // Nested form + hidden name="action" breaks Publish (overwrites WP action=editpost).
        $send_now_url = wp_nonce_url(
            admin_url('admin-post.php?action=krv_max_send_now&post_id='.(int)$post->ID),
            'krv_max_send_now_'.(int)$post->ID
        );
        echo '<p style="margin-top:10px;"><a class="button button-secondary" href="'.esc_url($send_now_url).'" onclick="return confirm(\'Отправить эту запись в MAX прямо сейчас?\');">Отправить сейчас</a></p>';
    }

    public static function save_metabox(int $post_id, WP_Post $post): void {
        if (!self::is_supported_post_type($post->post_type)) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;

        if (!isset($_POST['krv_max_metabox_nonce'])) return;
        $metabox_nonce = sanitize_text_field(wp_unslash((string) $_POST['krv_max_metabox_nonce']));
        if (!wp_verify_nonce($metabox_nonce, 'krv_max_metabox')) return;
        if (!current_user_can('edit_post',$post_id)) return;

        $disable = !empty($_POST['krv_max_disable']) ? 1 : 0;
        if ($disable) update_post_meta($post_id,self::META_DISABLE,1);
        else delete_post_meta($post_id,self::META_DISABLE);

        if (isset($_POST['krv_max_override'])) {
            $txt = sanitize_textarea_field(wp_unslash((string) $_POST['krv_max_override']));
            if ($txt !== '') update_post_meta($post_id,self::META_OVERRIDE,$txt);
            else delete_post_meta($post_id,self::META_OVERRIDE);
        }
    }

    /* ================= PUBLISH → QUEUE ================= */

    public static function queue_on_publish(string $new_status, string $old_status, WP_Post $post): void {
        if (!self::is_supported_post_type($post->post_type)) return;
        if ($new_status !== 'publish') return;
        if ($old_status === 'publish') return;

        $post_id = (int)$post->ID;

        // transition_post_status runs BEFORE save_post, so the metabox checkbox
        // is not in postmeta yet — read the current request first.
        if (self::is_disable_requested_for_post($post_id)) {
            return;
        }

        // transition_post_status and a direct second call in the same request must queue once.
        if (isset(self::$queued_in_request[$post_id])) {
            return;
        }

        self::queue_post($post_id,'Auto queue on publish');
        self::trigger_queue_worker();
    }

    /**
     * True if this post must not be sent to MAX (metabox checkbox or saved meta).
     * Safe during transition_post_status (before save_metabox writes meta).
     */
    private static function is_disable_requested_for_post(int $post_id): bool {
        $metabox_nonce = isset($_POST['krv_max_metabox_nonce'])
            ? sanitize_text_field(wp_unslash((string) $_POST['krv_max_metabox_nonce']))
            : '';
        if ($metabox_nonce !== '' && wp_verify_nonce($metabox_nonce, 'krv_max_metabox')) {
            // Explicit checkbox state from the same editor submit.
            return !empty($_POST['krv_max_disable']);
        }
        return (int)get_post_meta($post_id, self::META_DISABLE, true) === 1;
    }

    public static function queue_on_future_publish(WP_Post $post): void {
        // Kept for external callers. The hook itself is not registered: transition_post_status covers it.
        self::queue_on_publish('publish', 'future', $post);
    }

    private static function queue_post(int $post_id, string $why=''): void {
        $stamp = self::current_install_stamp();
        if (
            isset(self::$queued_in_request[$post_id])
            && self::$queued_in_request[$post_id] === $stamp
            && (string) get_post_meta($post_id, self::META_STATUS, true) === 'queued'
            && (string) get_post_meta($post_id, self::META_QSTAMP, true) === $stamp
        ) {
            return;
        }

        update_post_meta($post_id,self::META_STATUS,'queued');
        delete_post_meta($post_id,self::META_ERROR);
        delete_post_meta($post_id,self::META_TARGET_RESULTS);
        update_post_meta($post_id,self::META_ATTEMPTS,0);
        $now = time();
        update_post_meta($post_id,self::META_NEXTTRY,$now);
        update_post_meta($post_id,self::META_QUEUEDAT,$now);
        update_post_meta($post_id,self::META_QSTAMP,$stamp);
        self::$queued_in_request[$post_id] = $stamp;
        self::log('queue',0,$post_id,$why ?: 'queued');
        self::clear_queue_count_cache();
    }

    private static function requeue_post_with_current_settings(int $post_id, string $why=''): void {
        self::preserve_sent_hash_for_requeue($post_id);
        delete_post_meta($post_id,self::META_ERROR);
        delete_post_meta($post_id,self::META_TARGET_RESULTS);
        // A publish earlier in this request must not block an explicit requeue.
        unset(self::$queued_in_request[$post_id]);
        self::queue_post($post_id, $why);
    }

    /**
     * Keep the previous delivery hash instead of dropping it silently.
     */
    private static function preserve_sent_hash_for_requeue(int $post_id): void {
        $prev = get_post_meta($post_id, self::META_SENTHASH, true);
        if (!is_string($prev) || $prev === '') {
            return;
        }
        update_post_meta($post_id, self::META_SENTHASH_PREV, $prev);
        self::log('requeue_reset', 0, $post_id, 'previous sent_hash stored in _krv_max_sent_hash_prev');
        delete_post_meta($post_id, self::META_SENTHASH);
    }

    private static function trigger_queue_worker(): void {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, self::CRON_SCHEDULE, self::CRON_HOOK);
        }

        $next = wp_next_scheduled(self::CRON_HOOK);
        if (!$next || $next > time() + 30) {
            wp_schedule_single_event(time() + 5, self::CRON_HOOK);
        }
        self::spawn_cron();
    }

    private static function spawn_cron(): void {
        // A loopback HTTP call does nothing useful when WP-Cron is disabled.
        // The site cron should run `wp cron event run --due-now` instead.
        if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
            return;
        }
        $url = site_url('wp-cron.php?doing_wp_cron=' . urlencode((string)microtime(true)));
        wp_remote_post($url, ['timeout'=>1,'blocking'=>false]);
    }

    /* ================= CRON ================= */

    public static function cron_schedules(array $schedules): array {
        if (!isset($schedules[self::CRON_SCHEDULE])) {
            $schedules[self::CRON_SCHEDULE] = ['interval'=>60,'display'=>'Every Minute (MAX Autopost)'];
        }
        return $schedules;
    }

    /**
     * Process the queue.
     *
     * $force bypasses the worker switch (manual run / legacy callers).
     * $limit 0 means the "Постов за запуск" setting.
     * $post_id > 0 sends only that post via send_post_now() and ignores the queue head.
     *
     * Old callers process_queue(true) keep working.
     */
    public static function process_queue(bool $force = false, int $limit = 0, int $post_id = 0): void {
        if ($post_id > 0) {
            self::send_post_now($post_id);
            return;
        }
        if (!$force && !self::is_worker_enabled()) {
            return;
        }
        if (!self::acquire_named_lock(self::CRON_LOCK_KEY, self::CRON_LOCK_TTL)) {
            return;
        }

        if (function_exists('set_time_limit')) {
            // Shared hosts kill the batch when the default limit is 30 seconds.
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
            @set_time_limit(self::RUN_BUDGET_SEC + 30);
        }

        $now = time();
        $started = microtime(true);
        $cutoff = (int) get_option(self::CUTOFF_OPT, 0);
        $install_stamp = self::current_install_stamp();
        $take = $limit > 0 ? $limit : self::batch_per_run();
        $take = max(1, min(self::CLI_LIMIT_MAX, $take));
        $interval = self::send_interval_sec();

        try {
            $query_args = [
                'post_type' => self::supported_post_types(),
                'post_status' => 'publish',
                'posts_per_page' => $take,
                'orderby' => 'meta_value_num',
                'meta_key' => self::META_NEXTTRY,
                'order' => 'ASC',
                'no_found_rows' => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
                'ignore_sticky_posts' => true,
                'meta_query' => [
                    ['key' => self::META_STATUS, 'value' => 'queued'],
                    [
                        'relation' => 'OR',
                        ['key' => self::META_NEXTTRY, 'compare' => 'NOT EXISTS'],
                        ['key' => self::META_NEXTTRY, 'value' => $now, 'type' => 'NUMERIC', 'compare' => '<='],
                    ],
                    ['key' => self::META_QUEUEDAT, 'value' => $cutoff, 'type' => 'NUMERIC', 'compare' => '>='],
                    ['key' => self::META_QSTAMP, 'value' => $install_stamp],
                ],
            ];
            $only = apply_filters('krv_max_autopost_process_queue_ids', null);
            if (is_array($only)) {
                $only_ids = array_values(array_filter(array_map('intval', $only)));
                if ($only_ids === []) {
                    return;
                }
                $query_args['post__in'] = $only_ids;
            }

            $q = new WP_Query($query_args);
            $processed = 0;

            foreach ($q->posts as $p) {
                if ($processed >= $take) {
                    break;
                }
                if ((microtime(true) - $started) >= self::RUN_BUDGET_SEC) {
                    break;
                }
                if ($processed > 0 && $interval > 0) {
                    $remain = self::RUN_BUDGET_SEC - (microtime(true) - $started);
                    if ($remain < $interval) {
                        break;
                    }
                    sleep($interval);
                }

                self::renew_named_lock(self::CRON_LOCK_KEY, self::CRON_LOCK_TTL);

                $post_id_row = (int) (is_object($p) ? $p->ID : $p);
                $qstatus = (string) get_post_meta($post_id_row, self::META_STATUS, true);
                if ($qstatus !== 'queued') {
                    if (!empty(self::get_settings()['debug'])) {
                        self::log('skip_not_queued', 0, $post_id_row, 'status=' . $qstatus);
                    }
                    continue;
                }

                $res = self::send_post_now($post_id_row);
                $processed++;
                $status = (string) ($res['status'] ?? '');
                if ($status === 'rate_limited') {
                    break;
                }
            }
        } finally {
            self::release_named_lock(self::CRON_LOCK_KEY);
            self::clear_queue_count_cache();
        }
    }

    private static function retry_delay(int $attempt): ?int {
        $i = $attempt - 1;
        return array_key_exists($i, self::$backoff) ? (int)self::$backoff[$i] : null;
    }

    /* ================= ADMIN ACTIONS ================= */

    public static function handle_send_test(): void {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer('krv_max_send_test');

        $rate_key = 'krv_max_test_rate_' . get_current_user_id();
        if (get_transient($rate_key)) {
            self::notice('warning', 'Подождите немного перед повторной тестовой отправкой.');
            wp_safe_redirect(admin_url('admin.php?page=krv-max-autopost&tab=settings'));
            exit;
        }
        set_transient($rate_key, 1, 15);

        $s = self::get_settings();
        $token = self::token($s);
        $targets = self::target_chat_ids($s);

        if ($token === '' || empty($targets)) {
            self::notice('error','Не задан token или chat_id.');
            wp_safe_redirect(admin_url('admin.php?page=krv-max-autopost&tab=settings'));
            exit;
        }

        $test_content = self::build_test_content($s);
        $payload = self::apply_notify_to_payload(
            ['text' => (string)$test_content['text']],
            !empty($s['notify'])
        );

        if (!empty($test_content['format'])) {
            $payload['format'] = (string)$test_content['format'];
        }
        if (!empty($s['debug'])) {
            self::log('test_payload', 0, 0, 'mode='.(string)$test_content['mode'].'; format='.(string)($payload['format'] ?? '').'; line_breaks='.substr_count((string)$payload['text'], "\n").'; text='.self::short((string)$payload['text']));
        }

        $attachments = [];
        $test_has_image = false;
        $test_send_mode = 'test_text_only';

        if (!empty($s['include_image']) && function_exists('curl_init')) {
            $mode = (string)($s['image_source_mode'] ?? 'post_or_site');
            if (self::normalize_image_source_mode($mode) !== 'post_only') {
                $site_icon = (int)get_option('site_icon');
                if ($site_icon) {
                    $file = get_attached_file($site_icon);
                    if (is_string($file) && $file && file_exists($file)) {
                        $up = self::upload($file, $token, 0);

                        if ($up !== false && self::has_media_payload_markers($up)) {
                            $attachments[] = [
                                'type'    => 'image',
                                'payload' => $up,
                            ];
                            $test_has_image = true;
                        } else {
                            self::log('test_image_skip', 0, 0, 'Upload вернул невалидный media payload, тест отправлен как text-only');
                        }
                    } else {
                        self::log('test_image_skip', 0, 0, 'Файл site_icon не найден, тест отправлен как text-only');
                    }
                } else {
                    self::log('test_image_skip', 0, 0, 'site_icon не задан, тест отправлен как text-only');
                }
            } else {
                self::log('test_image_skip', 0, 0, 'Режим post_only для теста без поста, тест отправлен как text-only');
            }
        }

        $buttons = self::build_inline_keyboard_buttons($s, home_url('/'));
        if (!empty($buttons)) {
            $attachments[] = [
                'type' => 'inline_keyboard',
                'payload' => [
                    'buttons' => [$buttons],
                ],
            ];
        }

        if (!empty($attachments)) {
            $payload['attachments'] = $attachments;
            $test_send_mode = $test_has_image ? 'test_with_image' : 'test_with_keyboard';
        }
        if (!empty($s['debug'])) {
            self::log('test_attachments', 0, 0, 'attachments_count='.(int)count($attachments).'; button_count='.(int)count($buttons).'; has_image='.(int)$test_has_image);
        }
        self::log('test_send_mode', 0, 0, $test_send_mode);

        $dispatch = self::dispatch_to_targets(
            $payload,
            $targets,
            $token,
            0,
            (bool)$s['debug'],
            (string)$test_content['mode'],
            (string)$test_content['plain_fallback']
        );

        $worker_msg = '';
        if (($dispatch['status'] === 'success' || $dispatch['status'] === 'partial_success')
            && !empty($s['enable_worker_after_test'])) {
            update_option(self::WORKER_ENABLED_OPT, 1, false);
            $worker_msg = ' Автоворкер включён (как выбрано в настройках).';
        }

        $notice_type = $dispatch['status'] === 'error'
            ? 'error'
            : ($dispatch['status'] === 'partial_success' ? 'warning' : 'success');

        self::notice($notice_type, 'Тест: '.$dispatch['message'].$worker_msg);

        wp_safe_redirect(admin_url('admin.php?page=krv-max-autopost&tab=settings'));
        exit;
    }

    public static function handle_clear_logs(): void {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer('krv_max_clear_logs');
        delete_option(self::LOG_OPT);
        self::notice('success', 'Логи очищены.');
        wp_safe_redirect(admin_url('admin.php?page=krv-max-autopost&tab=logs'));
        exit;
    }

    public static function handle_dismiss_upgrade_notice(): void {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer('krv_max_dismiss_upgrade_notice');
        delete_option(self::UPGRADE_NOTICE_OPT);
        wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=krv-max-autopost'));
        exit;
    }
    public static function handle_run_queue(): void {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer('krv_max_run_queue');
        $n = self::batch_per_run();
        self::process_queue(true);
        self::clear_queue_count_cache();
        self::notice('success', 'Очередь запущена вручную (до '.$n.' постов, пауза '.self::send_interval_sec().' с).');
        wp_safe_redirect(admin_url('admin.php?page=krv-max-autopost&tab=queue'));
        exit;
    }

    public static function handle_worker_enable(): void {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer('krv_max_worker_enable');
        self::set_worker_enabled(true);
        self::notice('success','Автоворкер включен.');
        wp_safe_redirect(admin_url('admin.php?page=krv-max-autopost&tab=queue'));
        exit;
    }

    public static function handle_worker_disable(): void {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer('krv_max_worker_disable');
        self::set_worker_enabled(false);
        self::notice('success','Автоворкер выключен.');
        wp_safe_redirect(admin_url('admin.php?page=krv-max-autopost&tab=queue'));
        exit;
    }

    public static function handle_requeue_errors(): void {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer('krv_max_requeue_errors');

        $posts = get_posts([
            'post_type'=>self::supported_post_types(),
            'post_status'=>'any',
            'numberposts'=>self::REQUEUE_BATCH,
            'fields'=>'ids',
            'meta_key'=>self::META_STATUS,
            'meta_value'=>'error',
            'orderby'=>'ID',
            'order'=>'DESC',
        ]);

        foreach ($posts as $id) {
            self::queue_post((int)$id,'Requeue error batch');
        }

        $n = count($posts);
        if ($n > 0) {
            self::trigger_queue_worker();
        }
        self::clear_queue_count_cache();
        self::notice('success','В очередь из ошибок: '.$n.' (пачка до '.self::REQUEUE_BATCH.'). Повторите для следующей пачки.');
        wp_safe_redirect(admin_url('admin.php?page=krv-max-autopost&tab=queue'));
        exit;
    }

    public static function handle_send_now(): void {
        if (!current_user_can('edit_posts')) wp_die('Forbidden');

        // Prefer POST; allow GET only with valid nonce (row actions / bookmarks).
        $post_id = 0;
        if (isset($_POST['post_id'])) {
            $post_id = (int)$_POST['post_id'];
        } elseif (isset($_GET['post_id'])) {
            $post_id = (int)$_GET['post_id'];
        }
        if (!$post_id) wp_die('Bad request');
        $post = get_post($post_id);
        if (!$post) wp_die('Bad request');
        if (!current_user_can('edit_post', $post_id)) wp_die('Forbidden');
        check_admin_referer('krv_max_send_now_'.$post_id);

        // Admin "send now" may resend after an edit. Identical content still hits the hash guard inside send().
        $res = self::send($post_id, false);
        $status = (string) ($res['status'] ?? 'error');
        $reason = (string) ($res['reason'] ?? '');

        if ($status === 'skipped' && $reason === 'already_sent') {
            self::notice('info', 'Уже отправлено ранее (dedupe). Повтор в MAX не ушёл.');
        } elseif ($status === 'rate_limited') {
            self::apply_send_outcome($post_id, $res);
            self::notice('warning', 'MAX ответил 429. Пост оставлен в очереди: '.self::short((string) ($res['message'] ?? '')));
        } else {
            self::apply_send_outcome($post_id, $res);
            if ($status === 'success' || $status === 'sent') {
                self::notice('success', 'Отправлено в MAX.');
            } elseif ($status === 'partial_success') {
                self::notice('warning', 'Частично отправлено: '.self::short((string) ($res['message'] ?? '')));
            } else {
                self::notice('error', 'Ошибка: '.self::short((string) ($res['message'] ?? '')));
            }
        }

        wp_safe_redirect(wp_get_referer() ?: admin_url('edit.php'));
        exit;
    }


    public static function handle_queue_now(): void {
        if (!current_user_can('edit_posts')) wp_die('Forbidden');

        $post_id = 0;
        if (isset($_POST['post_id'])) {
            $post_id = (int)$_POST['post_id'];
        } elseif (isset($_GET['post_id'])) {
            $post_id = (int)$_GET['post_id'];
        }
        if (!$post_id) wp_die('Bad request');
        $post = get_post($post_id);
        if (!$post) wp_die('Bad request');
        if (!current_user_can('edit_post', $post_id)) wp_die('Forbidden');
        check_admin_referer('krv_max_queue_now_'.$post_id);
        if (!self::is_supported_post_type($post->post_type)) wp_die('Bad request');

        self::queue_post($post_id,'Manual queue');
        self::trigger_queue_worker();
        self::notice('success','Материал поставлен в очередь MAX.');

        wp_safe_redirect(wp_get_referer() ?: admin_url('edit.php'));
        exit;
    }

    public static function handle_queue_all_published(): void {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer('krv_max_queue_all_published');

        $posts = self::queue_all_published_ids();

        foreach ($posts as $id) {
            self::queue_post((int)$id,'Bulk queue published batch');
        }

        $n = count($posts);
        $targets_n = count(self::target_chat_ids(self::get_settings()));
        if ($n > 0) {
            self::trigger_queue_worker();
        }
        self::clear_queue_count_cache();
        self::notice(
            'success',
            'В очередь добавлено: '.$n.' (пачка до '.self::REQUEUE_BATCH.'). Целей: '.$targets_n.
            '. Ориентир до '.($n * $targets_n).' сообщений. Повторите кнопку для следующей пачки.'
        );
        wp_safe_redirect(admin_url('admin.php?page=krv-max-autopost&tab=queue'));
        exit;
    }

    public static function handle_requeue_published_current_settings(): void {
        if (!current_user_can('manage_options')) wp_die('Forbidden');

        $confirmed = !empty($_POST['krv_max_requeue_confirm']);
        $nonce = isset($_REQUEST['_wpnonce']) ? sanitize_text_field(wp_unslash((string) $_REQUEST['_wpnonce'])) : '';
        $nonce_ok = $nonce !== '' && (
            wp_verify_nonce($nonce, 'krv_max_requeue_published_execute')
            || wp_verify_nonce($nonce, 'krv_max_requeue_published_current_settings')
        );
        if (!$nonce_ok) {
            wp_die('Bad nonce');
        }

        // Checkbox + a dedicated execute nonce. JS confirm is not enough, and the preview nonce cannot execute.
        if (!$confirmed || !wp_verify_nonce($nonce, 'krv_max_requeue_published_execute')) {
            self::notice('warning', 'Переочередь не выполнена: нет подтверждения «Да, переотправить». Ничего не изменено.');
            wp_safe_redirect(admin_url('admin.php?page=krv-max-autopost&tab=queue&requeue_preview=1'));
            exit;
        }

        $include_sent = !empty($_POST['krv_max_requeue_include_sent']);
        $result = self::requeue_published_execute($include_sent);
        $targets_n = count(self::target_chat_ids(self::get_settings()));
        $requeued = (int) $result['requeued'];
        $message = 'Переочередь (пачка): '.$requeued.' постов, целей: '.$targets_n.
            ', ориентир до '.($requeued * $targets_n).' сообщений. Повторите просмотр для следующей пачки.';
        if (!$include_sent) {
            $message .= ' Уже отправленные (sent / partial_success) не трогались.';
        }
        if ((int) $result['skipped_disabled'] > 0) {
            $message .= ' Пропущено «Не отправлять»: '.(int) $result['skipped_disabled'].'.';
        }
        if ((int) $result['skipped_sent'] > 0) {
            $message .= ' Пропущено уже отправленных: '.(int) $result['skipped_sent'].'.';
        }

        self::notice('success', $message);
        wp_safe_redirect(admin_url('admin.php?page=krv-max-autopost&tab=queue'));
        exit;
    }

    /* ================= ROW / BULK ================= */

    public static function row_action(array $actions, WP_Post $post): array {
        if (!self::is_supported_post_type($post->post_type)) return $actions;
        if (!current_user_can('edit_post', $post->ID)) return $actions;

        $url = wp_nonce_url(
            admin_url('admin-post.php?action=krv_max_send_now&post_id='.(int)$post->ID),
            'krv_max_send_now_'.(int)$post->ID
        );
        $queue_url = wp_nonce_url(
            admin_url('admin-post.php?action=krv_max_queue_now&post_id='.(int)$post->ID),
            'krv_max_queue_now_'.(int)$post->ID
        );
        $actions['krv_max_send'] = '<a href="'.esc_url($url).'" onclick="return confirm(\'Отправить эту запись в MAX прямо сейчас?\');">Отправить в MAX</a>';
        $actions['krv_max_queue'] = '<a href="'.esc_url($queue_url).'" onclick="return confirm(\'Поставить эту запись в очередь MAX?\');">В очередь MAX</a>';
        return $actions;
    }

    public static function bulk_action(array $actions): array {
        $actions['krv_max_bulk'] = 'Поставить в очередь MAX';
        return $actions;
    }

    public static function handle_bulk(string $redirect_to, string $doaction, array $post_ids): string {
        if ($doaction !== 'krv_max_bulk') return $redirect_to;

        $queued = 0;

        foreach ($post_ids as $id) {
            $post = get_post((int)$id);
            if (!$post || !self::is_supported_post_type($post->post_type) || !current_user_can('edit_post', (int)$id)) {
                continue;
            }
            self::queue_post((int)$id,'Bulk queue');
            $queued++;
        }

        if ($queued > 0) {
            self::trigger_queue_worker();
            self::notice('success','Посты добавлены в очередь.');
        } else {
            self::notice('warning','Нет доступных постов для постановки в очередь.');
        }
        return $redirect_to;
    }

    /* ================= CORE: send / upload / api ================= */

    private static function send(int $post_id, bool $force = false): array {
        $s = self::get_settings();
        $token = self::token($s);
        $targets = self::target_chat_ids($s);

        if ($token === '' || empty($targets)) return ['status'=>'error', 'reason'=>'not_configured', 'message'=>'Не задан token/chat_id', 'results'=>[]];

        $post = get_post($post_id);
        if (!$post) return ['status'=>'error', 'reason'=>'not_found', 'message'=>'Пост не найден', 'results'=>[]];
        if (!self::is_supported_post_type($post->post_type)) return ['status'=>'error', 'reason'=>'unsupported_type', 'message'=>'Тип записи не поддерживается', 'results'=>[]];
        if ($post->post_status !== 'publish') return ['status'=>'error', 'reason'=>'not_published', 'message'=>'Можно отправлять только опубликованные материалы', 'results'=>[]];

        if ((int)get_post_meta($post_id,self::META_DISABLE,true) === 1) return ['status'=>'error', 'reason'=>'disabled', 'message'=>'Отключено в метабоксе.', 'results'=>[]];

        $message = self::build_message_content($post_id, $s);
        $text = (string)$message['text'];
        $url  = get_permalink($post_id);
        $append = self::get_append_text_variants($s);

        $payload = self::apply_notify_to_payload(['text' => $text], !empty($s['notify']));
        if (!empty($message['format'])) {
            $payload['format'] = (string)$message['format'];
        }

        $image_file = null;
        if (!empty($s['include_image']) && function_exists('curl_init')) {
            $image_file = self::resolve_image_file($post_id, $s);
        }

        // Dedupe before image upload (stable hash w/o upload payload)
        $sig = [
            'text'=>$payload['text'],
            'format'=>(string)($payload['format'] ?? ''),
            'notify'=>$payload['notify'],
            'has_image'=>(int)!empty($image_file),
            'has_button'=>(int)!empty($s['add_button']),
            'button_text'=>(string)$s['button_text'],
            'url'=>$url,
            'has_subscribe_button'=>(int)!empty($s['add_subscribe_button']),
            'subscribe_button_text'=>(string)($s['subscribe_button_text'] ?? ''),
            'subscribe_button_url'=>(string)($s['subscribe_button_url'] ?? ''),
            'targets'=>$targets,
            'post_modified_gmt'=>get_post_modified_time('U', true, $post_id),
        ];
        $hash = hash('sha256', wp_json_encode($sig, JSON_UNESCAPED_UNICODE));
        $prev = (string)get_post_meta($post_id,self::META_SENTHASH,true);
        if (!$force && $prev !== '' && hash_equals($prev,$hash)) {
            if (!empty($s['debug'])) {
                self::log('dedupe_skip', 0, $post_id, 'already sent (hash match)');
            }
            $prev_results = get_post_meta($post_id, self::META_TARGET_RESULTS, true);
            $prev_results = is_array($prev_results) ? $prev_results : [];
            return [
                'status' => 'skipped',
                'reason' => 'already_sent',
                'message' => 'Уже отправлено ранее (dedupe).',
                'results' => $prev_results,
            ];
        }

        if (!empty($s['debug'])) {
            self::log('send_mode', 0, $post_id, 'mode='.(string)$message['mode'].'; format='.(string)($message['format'] ?? '').'; append='.(int)($append['raw'] !== ''));
            self::log('send_payload', 0, $post_id, 'format='.(string)($payload['format'] ?? '').'; line_breaks='.substr_count($text, "\n").'; text='.self::short($text));
        }

        $attachments = [];

        // IMAGE first — soft-fail: SSL/CDN glitches must not block the whole send.
        if ($image_file) {
            $up = self::upload($image_file, $token, $post_id);
            if ($up === false) {
                self::log('send_image_skip', 0, $post_id, 'Upload failed, sending text-only (see upload_* logs)');
            } else {
                $attachments[] = ['type'=>'image','payload'=>$up]; // {token} or {url}
            }
        }

        // BUTTON second
        $buttons = self::build_inline_keyboard_buttons($s, (string)$url);
        if (!empty($buttons)) {
            $attachments[] = [
                'type'=>'inline_keyboard',
                'payload'=>[
                    'buttons'=>[$buttons],
                ],
            ];
        }

        if (!empty($attachments)) $payload['attachments'] = $attachments;
        if (!empty($s['debug'])) {
            self::log('send_attachments', 0, $post_id, 'attachments_count='.(int)count($attachments).'; has_image='.(int)(isset($attachments[0]) && ($attachments[0]['type'] ?? '') === 'image').'; button_count='.(int)count($buttons));
        }

        $dispatch = self::dispatch_to_targets(
            $payload,
            $targets,
            $token,
            $post_id,
            (bool)$s['debug'],
            (string)$message['mode'],
            (string)$message['plain_fallback']
        );
        if ($dispatch['status'] === 'success' || $dispatch['status'] === 'partial_success') {
            update_post_meta($post_id,self::META_SENTHASH,$hash);
        }
        return $dispatch;
    }

    /**
     * Upload flow:
     * 1) POST /uploads?type=image -> {url,type}
     * 2) POST upload_url multipart (data=@file) -> JSON ({token} or {"photos":{...:{token}}})
     * API2 POST /messages accepts only image.payload = {token} or {url}. Raw step2 JSON is normalized.
     */
    private static function upload(string $file, string $token, int $post_id) {
        if (!file_exists($file)) {
            self::log('upload_step0', 0, $post_id, 'File not found: '.$file);
            return false;
        }

        // step1
        $r1 = wp_remote_post(self::api_url('/uploads?type=image'), self::with_ssl_ca([
            'headers'=>[
                'Authorization'=>$token,
                'Content-Type'=>'application/json',
            ],
            'body'=>'{}',
            'timeout'=>20,
        ]));

        if (is_wp_error($r1)) {
            self::log('upload_step1', 0, $post_id, self::sanitize_upload_log_text($r1->get_error_message()));
            return false;
        }

        $code1 = (int)wp_remote_retrieve_response_code($r1);
        $body1 = (string)wp_remote_retrieve_body($r1);

        if ($code1 < 200 || $code1 >= 300) {
            self::log('upload_step1', $code1, $post_id, 'HTTP '.$code1.': '.self::sanitize_upload_log_text($body1));
            return false;
        }

        $j1 = json_decode($body1, true);
        if (!is_array($j1) || empty($j1['url'])) {
            self::log('upload_step1', $code1, $post_id, 'Bad JSON: '.self::sanitize_upload_log_text($body1));
            return false;
        }

        // step2. Redirects stay off: the URL already passed the host allowlist.
        $upload_url = (string)$j1['url'];
        if (!self::is_allowed_upload_url($upload_url)) {
            self::log('upload_step2', 0, $post_id, 'Rejected upload_url (SSRF guard): '.self::sanitize_upload_log_text($upload_url));
            return false;
        }

        $posted = self::post_image_file($upload_url, $file);
        if ($posted === null) {
            self::log('upload_step2', 0, $post_id, 'Could not read image file');
            return false;
        }
        $code2 = (int) $posted['code'];
        $out = (string) $posted['body'];
        if ($posted['error'] !== '') {
            self::log('upload_step2', $code2, $post_id, 'HTTP error: '.self::sanitize_upload_log_text($posted['error']));
            return false;
        }

        if ($code2 < 200 || $code2 >= 300) {
            self::log('upload_step2', $code2, $post_id, 'HTTP '.$code2.': '.self::sanitize_upload_log_text((string)$out));
            return false;
        }

        $j2 = json_decode((string)$out, true);

        if (!is_array($j2) || empty($j2)) {
            self::log('upload_step2', $code2, $post_id, 'Bad JSON: '.self::sanitize_upload_log_text((string)$out));
            return false;
        }

        $normalized = self::normalize_image_payload($j2);
        if ($normalized === null) {
            self::log('upload_step2', $code2, $post_id, 'No token/url in upload JSON: '.self::sanitize_upload_log_text((string)$out));
            return false;
        }

        return $normalized;
    }

    /**
     * MAX step2 expects multipart field "data". Redirects are disabled by the caller URL check.
     *
     * @return array{code:int,body:string,error:string}|null
     */
    private static function post_image_file(string $url, string $file): ?array {
        $raw = file_get_contents($file);
        if ($raw === false) {
            return null;
        }

        $filename = sanitize_file_name(basename($file));
        if ($filename === '') {
            $filename = 'image.jpg';
        }
        $mime = 'application/octet-stream';
        if (function_exists('wp_get_image_mime')) {
            $detected = wp_get_image_mime($file);
            if (is_string($detected) && preg_match('#^image/[a-z0-9.+-]+$#', $detected)) {
                $mime = $detected;
            }
        }

        $boundary = 'krvmax';
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $boundary .= wp_generate_password(8, false, false);
            if (!str_contains($raw, $boundary)) {
                break;
            }
        }
        if (str_contains($raw, $boundary)) {
            return null;
        }

        $body = '--' . $boundary . "\r\n"
            . 'Content-Disposition: form-data; name="data"; filename="' . $filename . "\"\r\n"
            . 'Content-Type: ' . $mime . "\r\n\r\n"
            . $raw . "\r\n"
            . '--' . $boundary . "--\r\n";

        $response = wp_remote_post($url, self::with_ssl_ca([
            'timeout' => 60,
            'redirection' => 0,
            'headers' => [
                'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
            ],
            'body' => $body,
        ]));

        if (is_wp_error($response)) {
            return [
                'code' => 0,
                'body' => '',
                'error' => $response->get_error_message(),
            ];
        }

        return [
            'code' => (int) wp_remote_retrieve_response_code($response),
            'body' => (string) wp_remote_retrieve_body($response),
            'error' => '',
        ];
    }


    /**
     * PhotoAttachmentRequestPayload: token, url and photos are mutually exclusive.
     * API2 rejects raw step2 JSON {"photos":{...}} with proto.payload.
     *
     * @param mixed $raw
     */
    private static function normalize_image_payload($raw): ?array {
        if (!is_array($raw) || empty($raw)) {
            return null;
        }

        $token = self::extract_image_token($raw);
        if ($token !== '') {
            return ['token' => $token];
        }

        if (!empty($raw['url']) && is_string($raw['url']) && preg_match('#^https://#i', $raw['url'])) {
            return ['url' => $raw['url']];
        }

        return null;
    }

    /**
     * Walk photos.* / token recursively and return the first non-empty token string.
     *
     * @param mixed $node
     */
    private static function extract_image_token($node, int $depth = 0): string {
        if ($depth > 6) {
            return '';
        }
        if (!is_array($node)) {
            return '';
        }
        if (!empty($node['token']) && is_string($node['token'])) {
            $t = trim($node['token']);
            if ($t !== '') {
                return $t;
            }
        }
        if (isset($node['photos']) && is_array($node['photos'])) {
            $from_photos = self::extract_image_token($node['photos'], $depth + 1);
            if ($from_photos !== '') {
                return $from_photos;
            }
        }
        foreach ($node as $item) {
            if (is_array($item)) {
                $found = self::extract_image_token($item, $depth + 1);
                if ($found !== '') {
                    return $found;
                }
            }
        }
        return '';
    }

    private static function discover_chats(string $token): array {
        // GET /chats removed by MAX in June 2026 (method.notfound / Path /chats is not recognized).
        // Listing chats now requires POST /subscriptions + storing bot_added events — out of scope
        // for this plugin. Chat ID is copied from the MAX client (channels are negative).
        unset($token);
        return [
            'items' => [],
            'error' => '',
            'unavailable' => true,
            'notice' => 'С июня 2026 MAX больше не отдаёт список чатов (метод GET /chats удалён). Chat ID копируется из клиента MAX: откройте канал или группу → скопируйте ID. У каналов ID обычно отрицательный, со знаком минус.',
        ];
    }

    private static function get_discovered_chats_cached(string $token): array {
        $cache_key = 'krv_max_discovered_chats';
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }
        $res = self::discover_chats($token);
        if (empty($res['error'])) {
            set_transient($cache_key, $res, 5 * MINUTE_IN_SECONDS);
        }
        return $res;
    }

    private static function max_get_json(string $url, string $token): array {
        $args = self::with_ssl_ca([
            'headers'=>[
                'Authorization'=>$token,
                'Accept'=>'application/json',
            ],
            'timeout'=>15,
        ]);
        $r = wp_remote_get($url, $args);

        if (is_wp_error($r)) {
            return ['error'=>$r->get_error_message(), 'json'=>null];
        }

        $code = (int)wp_remote_retrieve_response_code($r);
        $body = (string)wp_remote_retrieve_body($r);
        if ($code < 200 || $code >= 300) {
            return ['error'=>'HTTP '.$code.': '.self::short($body), 'json'=>null];
        }

        $j = json_decode($body, true);
        if (!is_array($j)) {
            return ['error'=>'Bad JSON: '.self::short($body), 'json'=>null];
        }

        return ['error'=>'', 'json'=>$j];
    }

    private static function is_list_array(array $arr): bool {
        $i = 0;
        foreach (array_keys($arr) as $k) {
            if ($k !== $i++) return false;
        }
        return true;
    }

    private static function normalize_chats_payload($json): array {
        if (!is_array($json)) return [];

        $list = [];
        if (isset($json['chats']) && is_array($json['chats'])) {
            $list = $json['chats'];
        } elseif (isset($json['items']) && is_array($json['items'])) {
            $list = $json['items'];
        } elseif (self::is_list_array($json)) {
            $list = $json;
        }

        $out = [];
        foreach ($list as $row) {
            if (!is_array($row)) continue;

            $id = '';
            foreach (['chat_id','id','chatId'] as $k) {
                if (isset($row[$k]) && (string)$row[$k] !== '') {
                    $id = (string)$row[$k];
                    break;
                }
            }
            if ($id === '') continue;

            $title = '';
            foreach (['title','name','chat_title'] as $k) {
                if (isset($row[$k]) && (string)$row[$k] !== '') {
                    $title = (string)$row[$k];
                    break;
                }
            }

            $type = '';
            foreach (['type','chat_type'] as $k) {
                if (isset($row[$k]) && (string)$row[$k] !== '') {
                    $type = (string)$row[$k];
                    break;
                }
            }

            $out[] = ['id'=>$id,'title'=>$title,'type'=>$type];
        }

        return $out;
    }

    /**
     * Base URL for MAX platform API. Filter: krv_max_api_host
     */
    private static function api_base(): string {
        $base = (string)apply_filters('krv_max_api_host', self::API_HOST);
        $base = rtrim(trim($base), '/');
        if ($base === '' || !preg_match('#^https?://#i', $base)) {
            $base = self::API_HOST;
        }
        return $base;
    }

    private static function api_url(string $path): string {
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . ltrim($path, '/');
        }
        return self::api_base() . $path;
    }

    /**
     * SSRF guard for MAX upload step2 URL returned by the API.
     */
    private static function is_allowed_upload_url(string $url): bool {
        $url = trim($url);
        if ($url === '' || !preg_match('#^https://#i', $url)) {
            return false;
        }

        $host = strtolower((string)(wp_parse_url($url, PHP_URL_HOST) ?: ''));
        if ($host === '') {
            return false;
        }

        $allowed_suffixes = [
            'max.ru',
            'oneme.ru',
            'okcdn.ru',
            'mycdn.me',
            'vkuserphoto.ru',
            'userapi.com',
        ];

        $ok = false;
        foreach ($allowed_suffixes as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                $ok = true;
                break;
            }
        }

        /**
         * Filter allowed upload hosts check. Return true to allow.
         *
         * @param bool   $ok
         * @param string $host
         * @param string $url
         */
        return (bool)apply_filters('krv_max_allow_upload_url', $ok, $host, $url);
    }

    /**
     * Put notify flag into message payload (single place for policy).
     */
    private static function apply_notify_to_payload(array $payload, bool $notify): array {
        $payload['notify'] = $notify;
        return $payload;
    }

    /**
     * MAX channels reject silent posts: errors.send-message.channel-notify when notify=false.
     */
    private static function is_channel_notify_error(string $message): bool {
        $m = strtolower($message);
        return str_contains($m, 'channel-notify')
            || str_contains($m, 'errors.send-message.channel-notify');
    }

    /**
     * POST to MAX messages endpoint for a single chat.
     *
     * @return array{ok:bool,message:string,message_id:string,http:int}
     */
    private static function api(array $payload, string $chat_id, string $token, int $post_id, bool $debug): array {
        if (($payload['format'] ?? '') === 'html' && isset($payload['text'])) {
            $payload['text'] = self::finalize_max_html_text((string)$payload['text']);
        }

        $url = self::api_url('/messages?chat_id=' . rawurlencode($chat_id));

        $args = self::with_ssl_ca([
            'headers'=>[
                'Authorization'=>$token,
                'Content-Type'=>'application/json',
            ],
            'body'=>wp_json_encode($payload, JSON_UNESCAPED_UNICODE),
            'timeout'=>20,
        ]);
        $r = wp_remote_post($url, $args);

        if (is_wp_error($r)) {
            $msg = $r->get_error_message();
            self::log('send', 0, $post_id, '[chat_id='.self::mask_chat_id_for_log($chat_id).'] WP_Error: '.$msg);
            return ['ok'=>false, 'message'=>$msg, 'message_id'=>'', 'http'=>0];
        }

        $code = (int)wp_remote_retrieve_response_code($r);
        $body = (string)wp_remote_retrieve_body($r);

        if ($code >= 200 && $code < 300) {
            if ($debug && $body !== '') self::log('send', $code, $post_id, '[chat_id='.self::mask_chat_id_for_log($chat_id).'] Response: '.self::short($body));
            $decoded = json_decode($body, true);
            $message_id = '';
            if (is_array($decoded)) {
                foreach (['message_id', 'id', 'msg_id'] as $key) {
                    if (!empty($decoded[$key])) {
                        $message_id = (string)$decoded[$key];
                        break;
                    }
                }
            }
            return ['ok'=>true, 'message'=>'success', 'message_id'=>$message_id, 'http'=>$code, 'rate_limited'=>false, 'retry_after'=>0];
        }

        $retry_after = $code === 429 ? self::retry_after_seconds($r) : 0;
        $error = 'HTTP '.$code.': '.self::short($body);
        self::log('send', $code, $post_id, '[chat_id='.self::mask_chat_id_for_log($chat_id).'] '.$error);
        return [
            'ok' => false,
            'message' => $error,
            'message_id' => '',
            'http' => $code,
            'rate_limited' => $code === 429,
            'retry_after' => $retry_after,
        ];
    }

    /**
     * Retry-After is either delta-seconds or an HTTP date.
     *
     * @param mixed $response
     */
    private static function retry_after_seconds($response): int {
        if (!is_array($response)) {
            return 0;
        }
        $raw = wp_remote_retrieve_header($response, 'retry-after');
        if ($raw === '' || $raw === []) {
            $raw = wp_remote_retrieve_header($response, 'Retry-After');
        }
        if (is_array($raw)) {
            $raw = (string) end($raw);
        }
        $raw = trim((string) $raw);
        if ($raw === '') {
            return 0;
        }
        if (preg_match('/^\d+$/', $raw)) {
            return max(0, min(86400, (int) $raw));
        }
        $ts = strtotime($raw);
        if ($ts === false) {
            return 0;
        }
        return max(0, min(86400, $ts - time()));
    }

    /**
     * API call + one retry when channel rejects notify=false.
     * Live MAX channels return errors.send-message.channel-notify for silent posts;
     * omitting notify (API default true) is accepted.
     *
     * @return array{ok:bool,message:string,message_id:string,http:int,notify_channel_retry:bool}
     */
    private static function api_with_notify_guard(array $payload, string $chat_id, string $token, int $post_id, bool $debug): array {
        $result = self::api($payload, $chat_id, $token, $post_id, $debug);
        $result['notify_channel_retry'] = false;

        if (!empty($result['ok']) || !empty($result['rate_limited'])) {
            return $result;
        }

        $wanted_silent = array_key_exists('notify', $payload) && $payload['notify'] === false;
        if (!$wanted_silent || !self::is_channel_notify_error((string)($result['message'] ?? ''))) {
            return $result;
        }

        $retry_payload = $payload;
        unset($retry_payload['notify']);

        self::log(
            'notify_channel_retry',
            (int)($result['http'] ?? 0),
            $post_id,
            '[chat_id='.self::mask_chat_id_for_log($chat_id).'] channel rejected notify=false; retry without notify field (API default true)'
        );

        $retry = self::api($retry_payload, $chat_id, $token, $post_id, $debug);
        $retry['notify_channel_retry'] = true;
        return $retry;
    }

    /**
     * Send payload to a single target; fallback to plain text if HTML/formatted fails.
     *
     * @return array{ok:bool,message:string,message_id:string,http:int,fallback_used:bool,format:string,notify_channel_retry:bool}
     */
    private static function send_to_target_with_fallback(array $payload, string $chat_id, string $token, int $post_id, bool $debug, string $format_mode, string $plain_fallback): array {
        $primary = self::api_with_notify_guard($payload, $chat_id, $token, $post_id, $debug);
        $primary['fallback_used'] = false;
        $primary['format'] = (string)($payload['format'] ?? '');

        if (!empty($primary['ok']) || !empty($primary['rate_limited'])) {
            return $primary;
        }

        $notify = array_key_exists('notify', $payload) ? (bool)$payload['notify'] : true;
        $has_attachments = !empty($payload['attachments']) && is_array($payload['attachments']);
        $used_html = ($format_mode === 'formatted') || ((string)($payload['format'] ?? '') !== '');

        // 1) Same attachments, drop format=html — proto.payload often comes from markup, not media.
        if ($has_attachments && $used_html) {
            $plain_with_att = $payload;
            unset($plain_with_att['format']);
            if ($plain_fallback !== '') {
                $plain_with_att['text'] = $plain_fallback;
            }
            $plain_with_att = self::apply_notify_to_payload($plain_with_att, $notify);

            self::log(
                'fallback',
                (int)($primary['http'] ?? 0),
                $post_id,
                '[chat_id='.self::mask_chat_id_for_log($chat_id).'] html failed, retry plain WITH attachments: '.self::short((string)($primary['message'] ?? 'unknown error'))
            );

            $retry_att = self::api_with_notify_guard($plain_with_att, $chat_id, $token, $post_id, $debug);
            if (!empty($retry_att['rate_limited'])) {
                $retry_att['fallback_used'] = true;
                $retry_att['format'] = '';
                return $retry_att;
            }
            if (!empty($retry_att['ok'])) {
                $retry_att['fallback_used'] = true;
                $retry_att['format'] = '';
                return $retry_att;
            }
            $primary = $retry_att;
        }

        // 2) Text-only. Also used when plain+image already failed (API2 proto.payload on attachments).
        if ($used_html || $has_attachments) {
            $text_only = self::apply_notify_to_payload(
                [
                    'text' => $plain_fallback !== ''
                        ? $plain_fallback
                        : self::limit_text(self::clean_publish_text((string)($payload['text'] ?? '')), self::get_settings()),
                ],
                $notify
            );

            self::log(
                'fallback',
                (int)($primary['http'] ?? 0),
                $post_id,
                '[chat_id='.self::mask_chat_id_for_log($chat_id).'] retry text-only: '.self::short((string)($primary['message'] ?? 'unknown error'))
            );

            $retry = self::api_with_notify_guard($text_only, $chat_id, $token, $post_id, $debug);
            $retry['fallback_used'] = true;
            $retry['format'] = '';
            return $retry;
        }

        return $primary;
    }

    /* ================= HELPERS ================= */
    private static function build_inline_keyboard_buttons(array $settings, string $default_url = ''): array {
        $buttons = [];

        if (!empty($settings['add_button']) && $default_url !== '') {
            $buttons[] = [
                'type' => 'link',
                'text' => (string)$settings['button_text'],
                'url'  => $default_url,
            ];
        }

        if (!empty($settings['add_subscribe_button'])) {
            $sub_url = self::sanitize_http_url((string)($settings['subscribe_button_url'] ?? ''));
            if ($sub_url !== '') {
                $buttons[] = [
                    'type' => 'link',
                    'text' => (string)($settings['subscribe_button_text'] ?? 'Подписаться'),
                    'url'  => $sub_url,
                ];
            }
        }

        return $buttons;
    }

    private static function supported_post_types(): array {
        $s = self::get_settings();
        $types = isset($s['enabled_post_types']) && is_array($s['enabled_post_types']) ? $s['enabled_post_types'] : [];
        $types = array_values(array_unique(array_filter(array_map(static fn($k) => sanitize_key((string)$k), $types))));

        $allowed = array_keys(self::available_post_types());
        $types = array_values(array_intersect($types, $allowed));

        return !empty($types) ? $types : ['post'];
    }

    private static function is_supported_post_type(string $post_type): bool {
        return in_array($post_type, self::supported_post_types(), true);
    }
    private static function available_post_types(): array {
        $objs = get_post_types([
            'public' => true,
            'show_ui' => true,
        ], 'objects');

        $out = [];
        foreach ($objs as $obj) {
            $name = sanitize_key((string)$obj->name);
            if ($name === '' || in_array($name, ['attachment', 'revision', 'nav_menu_item'], true)) continue;
            $label = is_string($obj->labels->singular_name ?? null) && $obj->labels->singular_name !== ''
                ? (string)$obj->labels->singular_name
                : (string)$obj->label;
            $out[$name] = $label !== '' ? $label : $name;
        }

        if (!isset($out['post'])) $out['post'] = 'Записи';
        return $out;
    }

    private static function normalize_image_source_mode(string $mode): string {
        return in_array($mode, ['post_or_site', 'post_only', 'site_only'], true) ? $mode : 'post_or_site';
    }

    private static function normalize_text_limit(int $limit): int {
        if ($limit < self::MIN_TEXT) return self::MIN_TEXT;
        if ($limit > self::MAX_TEXT) return self::MAX_TEXT;
        return $limit;
    }

    private static function normalize_message_format(string $mode): string {
        return in_array($mode, ['plain_text', 'formatted', 'excerpt_plain', 'title_only'], true) ? $mode : 'plain_text';
    }

    private static function is_bold_title_enabled(array $settings): bool {
        return !empty($settings['bold_title']);
    }

    private static function is_append_in_limit_enabled(array $settings): bool {
        return !empty($settings['append_in_limit']);
    }

    /**
     * Escape plain text for MAX HTML while preserving LF line breaks.
     */
    private static function plain_text_to_max_html(string $text): string {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        return esc_html($text);
    }

    /**
     * MAX strips unsupported <br>/<p> tags without inserting whitespace.
     * Convert them to literal LF before the payload reaches the API.
     */
    private static function finalize_max_html_text(string $html): string {
        $html = str_replace(["\r\n", "\r"], "\n", $html);
        $parts = preg_split('/(<pre\b[^>]*>.*?<\/pre>)/is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            $parts = [$html];
        }

        foreach ($parts as $index => $part) {
            if (($index % 2) === 1) {
                continue;
            }
            $part = preg_replace('/<\s*br\s*\/?\s*>/i', "\n", $part);
            $part = preg_replace('/<\s*\/?\s*p(?:\s[^>]*)?>/i', "\n\n", (string)$part);
            $part = preg_replace("/[ \t]*\n[ \t]*/u", "\n", (string)$part);
            $parts[$index] = preg_replace("/\n{3,}/u", "\n\n", (string)$part);
        }

        return trim(implode('', $parts));
    }

    /**
     * Build MAX HTML with a bold title and a literal blank line before body.
     * Does NOT include post_append_text — attach via append_html_block_for_max().
     */
    private static function compose_bold_title_html(string $title, string $body_plain): string {
        $title = self::clean_publish_text($title);
        $body_plain = ltrim(str_replace(["\r\n", "\r"], "\n", $body_plain), "\n");
        $body_plain = rtrim($body_plain, "\n");

        $html = '<b>' . esc_html($title) . '</b>';
        if ($body_plain !== '') {
            $html .= "\n\n" . self::plain_text_to_max_html($body_plain);
        }
        return self::finalize_max_html_text($html);
    }

    /**
     * Prepare «Текст после записи» for MAX HTML.
     * Keeps safe links and converts saved <br> tags to literal line breaks.
     */
    private static function prepare_append_html_for_max(string $html): string {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

        // Defense in depth — already kses'd on save, re-apply whitelist.
        $html = trim((string)wp_kses($html, self::append_allowed_html_tags()));
        if ($html === '') {
            return '';
        }

        // Ensure links are safe absolute http(s) only; keep label text safe.
        $html = preg_replace_callback('/<a\b([^>]*)>(.*?)<\/a>/is', static function ($m) {
            $attrs = (string)($m[1] ?? '');
            // Allow only text, line breaks and bold inside the link label.
            $inner = (string)wp_kses((string)($m[2] ?? ''), [
                'br' => [],
                'b' => [],
                'strong' => [],
            ]);
            $url = '';
            if (preg_match('/\bhref\s*=\s*(["\'])(.*?)\1/i', $attrs, $hm)) {
                $url = (string)$hm[2];
            } elseif (preg_match('/\bhref\s*=\s*([^\s>]+)/i', $attrs, $hm)) {
                $url = (string)$hm[1];
            }
            $url = esc_url(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ['http', 'https']);
            if ($url === '') {
                return $inner;
            }
            return '<a href="' . esc_attr($url) . '">' . $inner . '</a>';
        }, $html);

        return self::finalize_max_html_text((string)$html);
    }

    /**
     * Append signature block with a guaranteed gap before it.
     */
    private static function append_html_block_for_max(string $html, string $append_html): string {
        $append_html = self::prepare_append_html_for_max($append_html);
        if ($append_html === '') {
            return $html;
        }
        if ($html === '') {
            return $append_html;
        }
        return rtrim($html) . "\n\n" . $append_html;
    }

    /**
     * Strip trailing plain append (from append_plain_tail_preserving_end) off a plain message body.
     */
    private static function strip_trailing_append_plain(string $plain_body, string $append_plain): string {
        $plain_body = str_replace(["\r\n", "\r"], "\n", $plain_body);
        $plain_body = self::clean_publish_text($plain_body);
        $append_plain = self::clean_publish_text($append_plain);
        if ($append_plain === '' || $plain_body === '') {
            return rtrim($plain_body, "\n");
        }

        // Try several join styles used by append_plain_tail_preserving_end / clean_publish_text.
        $candidates = [
            "\n\n" . $append_plain,
            "\n" . $append_plain,
            $append_plain,
        ];
        foreach ($candidates as $suffix) {
            $body_len = mb_strlen($plain_body, 'UTF-8');
            $suf_len = mb_strlen($suffix, 'UTF-8');
            if ($suf_len <= $body_len && mb_substr($plain_body, $body_len - $suf_len, null, 'UTF-8') === $suffix) {
                return rtrim(mb_substr($plain_body, 0, $body_len - $suf_len, 'UTF-8'), "\n");
            }
        }

        return rtrim($plain_body, "\n");
    }

    /**
     * When bold_title is on, convert a finished plain message into MAX HTML with:
     * - <b>title</b>
     * - a literal blank line before body
     * - literal LF line breaks in body
     * - «Текст после записи» as a separate HTML block (keeps <a href>, not esc_html'd)
     *
     * Returns null when bold is off, title empty, or plain text is an override
     * that does not start with the post title (keep as plain).
     */
    private static function maybe_bold_title_html(string $plain_text, int $post_id, array $settings): ?string {
        if (!self::is_bold_title_enabled($settings)) {
            return null;
        }

        $title = self::clean_publish_text((string)get_the_title($post_id));
        if ($title === '') {
            return null;
        }

        $plain_text = str_replace(["\r\n", "\r"], "\n", (string)$plain_text);
        $plain_text = self::clean_publish_text($plain_text);
        $append = self::get_append_text_variants($settings);

        // Title-only (no body, maybe only append was added in plain form).
        if ($plain_text === $title) {
            return self::append_html_block_for_max(
                self::compose_bold_title_html($title, ''),
                (string)$append['html']
            );
        }

        $title_len = mb_strlen($title, 'UTF-8');

        // Preferred compose from build_*: "Title\n\nBody...\n\nAppendPlain"
        if (mb_substr($plain_text, 0, $title_len, 'UTF-8') === $title) {
            $rest = mb_substr($plain_text, $title_len, null, 'UTF-8');
            $rest = preg_replace('/^\n+/u', '', (string)$rest);
            $rest = (string)$rest;

            // Remove plain-converted append from the tail so we can re-attach real HTML links.
            $body_only = self::strip_trailing_append_plain($rest, (string)$append['plain']);

            $html = self::compose_bold_title_html($title, $body_only);
            $html = self::append_html_block_for_max($html, (string)$append['html']);
            return $html;
        }

        // Override / custom text that does not begin with the post title — do not force bold HTML.
        return null;
    }

    private static function sanitize_chat_id(string $chat_id): string {
        return trim(sanitize_text_field($chat_id));
    }

    private static function mask_chat_id_for_log(string $chat_id): string {
        $chat_id = self::sanitize_chat_id($chat_id);
        $len = strlen($chat_id);

        if ($chat_id === '') {
            return '[empty]';
        }
        if ($len <= 4) {
            return str_repeat('*', $len);
        }
        if ($len <= 8) {
            return substr($chat_id, 0, 1) . str_repeat('*', max(1, $len - 2)) . substr($chat_id, -1);
        }

        return substr($chat_id, 0, 2) . str_repeat('*', max(1, $len - 4)) . substr($chat_id, -2);
    }

    private static function sanitize_upload_log_text(string $text): string {
        $text = preg_replace('/"((?:token|authorization|upload_url|download_url|url))"\s*:\s*"[^"]*"/i', '"$1":"[redacted]"', $text);
        $text = preg_replace("/'((?:token|authorization|upload_url|download_url|url))'\\s*:\\s*'[^']*'/i", "'$1':'[redacted]'", $text);
        $text = preg_replace('/\b((?:token|authorization|upload_url|download_url|url))\b\s*=\s*([^\s,&;]+)/i', '$1=[redacted]', $text);
        $text = preg_replace('/\b(Bearer)\s+[A-Za-z0-9\-_\.\=:\/\+]+/i', '$1 [redacted]', $text);
        $text = preg_replace('~https?://[^\s"\'<>]+~i', '[redacted_url]', $text);
        return (string)$text;
    }

    private static function normalize_chat_ids_text(string $raw): string {
        $rows = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $normalized = [];
        foreach ($rows as $row) {
            $id = self::sanitize_chat_id((string)$row);
            if ($id !== '') {
                $normalized[] = $id;
            }
        }
        $normalized = array_values(array_unique($normalized));
        return implode("\n", $normalized);
    }
    private static function has_media_payload_markers($payload): bool {
        if (!is_array($payload) || empty($payload)) {
            return false;
        }

        if (!empty($payload['photos']) || !empty($payload['url']) || !empty($payload['token'])) {
            return true;
        }

        foreach ($payload as $value) {
            if (is_array($value) && self::has_media_payload_markers($value)) {
                return true;
            }
        }

        return false;
    }
    /**
     * Dispatch payload to all target chat IDs and aggregate results.
     *
     * @return array{status:string,message:string,results:array<int,array{chat_id:string,status:string,message_id:string,error:string}>}
     */
    private static function dispatch_to_targets(array $payload, array $targets, string $token, int $post_id, bool $debug, string $format_mode, string $plain_fallback): array {
        $results = [];
        $success = 0;

        foreach ($targets as $chat_id) {
            $chat_id = self::sanitize_chat_id((string)$chat_id);
            if ($chat_id === '') {
                continue;
            }

            $send = self::send_to_target_with_fallback($payload, $chat_id, $token, $post_id, $debug, $format_mode, $plain_fallback);
            if (!empty($send['rate_limited'])) {
                $retry_after = (int) ($send['retry_after'] ?? 0);
                $results[] = [
                    'chat_id' => $chat_id,
                    'status' => 'error',
                    'message_id' => '',
                    'error' => (string) ($send['message'] ?? 'HTTP 429'),
                ];
                $delay_label = $retry_after > 0 ? (string) $retry_after : 'backoff';
                return [
                    'status' => 'rate_limited',
                    'reason' => 'rate_limited',
                    'message' => 'HTTP 429: повтор через '.$delay_label.' с. Пачка остановлена.',
                    'results' => $results,
                    'retry_after' => $retry_after,
                ];
            }
            $row = [
                'chat_id' => $chat_id,
                'status' => !empty($send['ok']) ? 'success' : 'error',
                'message_id' => (string)($send['message_id'] ?? ''),
                'error' => !empty($send['ok']) ? '' : (string)($send['message'] ?? 'Unknown error'),
            ];
            $results[] = $row;
            self::log_target_result($post_id, $row);
            if ($debug) {
                self::log('dispatch_debug', 0, $post_id, '[chat_id='.self::mask_chat_id_for_log($chat_id).'] format_mode='.$format_mode.'; format='.(string)($send['format'] ?? '').'; fallback='.(int)!empty($send['fallback_used']));
            }

            if ($row['status'] === 'success') {
                $success++;
            }
        }

        $total = count($results);
        if ($total === 0) {
            return ['status'=>'error', 'message'=>'Нет валидных Chat ID для отправки.', 'results'=>[]];
        }

        if ($success === 0) {
            return [
                'status'  => 'error',
                'message' => self::friendly_dispatch_failure_message($results, $total),
                'results' => $results,
            ];
        }

        if ($success < $total) {
            return ['status'=>'partial_success', 'message'=>'Отправлено частично: '.$success.'/'.$total.' target.', 'results'=>$results];
        }

        return ['status'=>'success', 'message'=>'Успешно отправлено во все target: '.$success.'/'.$total.'.', 'results'=>$results];
    }

    /**
     * Human-readable failure when every target failed (surface channel-notify clearly).
     *
     * @param array<int,array{chat_id?:string,status?:string,message_id?:string,error?:string}> $results
     */
    private static function friendly_dispatch_failure_message(array $results, int $total): string {
        $base = 'Не удалось отправить ни в один target (0/'.$total.').';

        foreach ($results as $row) {
            if (!is_array($row)) {
                continue;
            }
            $err = (string)($row['error'] ?? '');
            if (self::is_channel_notify_error($err)) {
                return $base.' Причина: канал MAX отклонил silent-режим (notify=false, errors.send-message.channel-notify). '
                    .'Включите «Отправлять с notify (пуш подписчикам)» и повторите. '
                    .'Также проверьте, что бот — администратор канала с правом публиковать сообщения.';
            }
        }

        foreach ($results as $row) {
            if (!is_array($row)) {
                continue;
            }
            $err = trim((string)($row['error'] ?? ''));
            if ($err !== '') {
                return $base.' '.self::short($err);
            }
        }

        return $base;
    }

    private static function log_target_result(int $post_id, array $result): void {
        $chat_id = (string)($result['chat_id'] ?? '');
        $status = (string)($result['status'] ?? '');
        $message_id = (string)($result['message_id'] ?? '');
        $error = (string)($result['error'] ?? '');

        $msg = '[chat_id='.self::mask_chat_id_for_log($chat_id).'] status='.$status;
        if ($message_id !== '') {
            $msg .= '; message_id='.$message_id;
        }
        if ($error !== '') {
            $msg .= '; error='.self::short($error);
        } else {
            $msg .= '; success';
        }
        self::log('dispatch', 0, $post_id, $msg);
    }

    private static function target_results_summary($results): string {
        if (!is_array($results) || empty($results)) {
            return '-';
        }

        $parts = [];
        foreach ($results as $row) {
            if (!is_array($row)) continue;
            $chat_id = self::sanitize_chat_id((string)($row['chat_id'] ?? ''));
            $status = sanitize_key((string)($row['status'] ?? ''));
            if ($chat_id === '' || $status === '') continue;
            $parts[] = $chat_id . ': ' . $status;
        }

        return !empty($parts) ? implode(' | ', $parts) : '-';
    }

    private static function clean_publish_text(string $text): string {
        // Normalize newlines explicitly (\r\n / \r → \n). Keep blank lines (\n\n).
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // nbsp and similar → regular space
        $text = str_replace(["\xC2\xA0", "\xE2\x80\x87", "\xE2\x80\xAF"], ' ', $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $text);
        // Collapse horizontal whitespace only (do not touch newlines).
        $text = preg_replace('/[ \t]+/u', ' ', $text);
        // Trim spaces around each newline without removing blank lines.
        $text = preg_replace('/ *\n */u', "\n", $text);
        return trim((string)$text);
    }

    /**
     * Build an HTML envelope and stay within MAX's hard visible-text limit.
     * The plain variant is already length-limited and is safe as a local fallback.
     *
     * @return array{mode:string,text:string,format?:string,plain_fallback:string}
     */
    private static function wrap_html_message_result(string $mode, string $html, string $plain, ?int $visible_limit = null): array {
        $html = self::finalize_max_html_text($html);
        $visible_limit = $visible_limit === null
            ? self::MAX_TEXT
            : max(0, min(self::MAX_TEXT, $visible_limit));
        if (
            self::max_html_visible_length($html) > $visible_limit
            || mb_strlen($html, 'UTF-8') > self::API_TEXT_MAX
        ) {
            return [
                'mode' => $mode,
                'text' => $plain,
                'plain_fallback' => $plain,
            ];
        }

        return [
            'mode' => $mode,
            'text' => $html,
            'format' => 'html',
            'plain_fallback' => $plain,
        ];
    }

    private static function max_html_visible_length(string $html): int {
        $text = wp_strip_all_tags(self::finalize_max_html_text($html));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        return mb_strlen($text, 'UTF-8');
    }

    /**
     * Build final message envelope for a post based on format mode.
     *
     * @return array{mode:string,text:string,format?:string,plain_fallback:string}
     */
    private static function build_message_content(int $post_id, array $settings): array {
        $mode = self::normalize_message_format((string)($settings['message_format'] ?? 'plain_text'));

        if ($mode === 'formatted') {
            $formatted = self::build_formatted_text($post_id, $settings);
            if (empty($formatted['is_html'])) {
                $text = (string)$formatted['text'];
                return [
                    'mode' => 'formatted',
                    'text' => $text,
                    'plain_fallback' => $text,
                ];
            }
            $plain = self::build_text($post_id, array_merge($settings, ['message_format' => 'plain_text']));
            return self::wrap_html_message_result('formatted', (string)$formatted['text'], $plain);
        }

        if ($mode === 'excerpt_plain') {
            $excerpt = self::build_excerpt_plain_text($post_id, $settings);
            return self::wrap_plain_message_result('excerpt_plain', $excerpt, $post_id, $settings);
        }

        if ($mode === 'title_only') {
            $title_text = self::build_title_only_text($post_id, $settings);
            return self::wrap_plain_message_result('title_only', $title_text, $post_id, $settings);
        }

        $plain = self::build_text($post_id, $settings);
        return self::wrap_plain_message_result('plain_text', $plain, $post_id, $settings);
    }

    /**
     * Final envelope for plain-like modes (plain_text / excerpt_plain / title_only).
     * When bold_title is enabled, send documented MAX HTML with literal LF separators.
     *
     * @return array{mode:string,text:string,format?:string,plain_fallback:string}
     */
    private static function wrap_plain_message_result(string $mode, string $plain, int $post_id, array $settings): array {
        // bold_title → MAX HTML so title stays bold and line breaks remain visible.
        $bold_html = self::maybe_bold_title_html($plain, $post_id, $settings);
        if ($bold_html !== null) {
            return self::wrap_html_message_result($mode, $bold_html, $plain, mb_strlen($plain, 'UTF-8'));
        }
        return [
            'mode' => $mode,
            'text' => $plain,
            'plain_fallback' => $plain,
        ];
    }

    private static function build_test_content(array $settings): array {
        $mode = self::normalize_message_format((string)($settings['message_format'] ?? 'plain_text'));
        $url = home_url('/');
        $append = self::get_append_text_variants($settings);

        $plain_tail = "\n\nЭто тестовое сообщение плагина MAX Autopost. Оно специально сделано длиннее, чтобы пройти ограничение платформы MAX по минимальной длине текста. Здесь проверяются базовая отправка, форматирование, fallback в plain text и общая работа тестового режима. Если вы видите это сообщение в MAX, значит тестовая отправка работает корректно.";
        $html_tail  = "\n\nЭто тестовое сообщение плагина MAX Autopost. Оно специально сделано длиннее, чтобы пройти ограничение платформы MAX по минимальной длине текста. Здесь проверяются базовая отправка, форматирование, fallback в plain text и общая работа тестового режима. Если вы видите это сообщение в MAX, значит тестовая отправка работает корректно.";

        if ($mode === 'formatted') {
            $title_html = self::is_bold_title_enabled($settings)
                ? '<b>MAX Autopost: тест форматирования</b>'
                : 'MAX Autopost: тест форматирования';
            $formatted = $title_html."\n\n<em>Курсивный текст</em>\n<a href=\"".esc_url($url)."\">Ссылка на сайт</a>\n\n• Элемент списка 1\n• Элемент списка 2\n\n<code>code_example()</code>".$html_tail;
            $formatted = self::append_html_block_for_max($formatted, (string)$append['html']);
            $plain = "MAX Autopost: тест форматирования\n\nКурсивный текст\nСсылка: ".$url."\n\n• Элемент списка 1\n• Элемент списка 2\n\ncode_example()".$plain_tail;
            $plain = self::append_plain_tail_preserving_end($plain, (string)$append['plain'], $settings);

            return self::wrap_html_message_result('formatted', $formatted, $plain, mb_strlen($plain, 'UTF-8'));
        }

        if ($mode === 'title_only') {
            $title = 'MAX Autopost: тест (только заголовок)';
            $plain = self::append_plain_tail_preserving_end($title . $plain_tail, (string)$append['plain'], $settings);
            if (self::is_bold_title_enabled($settings)) {
                $html = self::append_html_block_for_max(
                    '<b>'.esc_html($title).'</b>'.$html_tail,
                    (string)$append['html']
                );
                return self::wrap_html_message_result('title_only', $html, $plain, mb_strlen($plain, 'UTF-8'));
            }
            return [
                'mode' => 'title_only',
                'text' => $plain,
                'plain_fallback' => $plain,
            ];
        }

        $plain = self::append_plain_tail_preserving_end("MAX Autopost: тест\n\n".$url.$plain_tail, (string)$append['plain'], $settings);
        if (self::is_bold_title_enabled($settings)) {
            $html = self::append_html_block_for_max(
                '<b>MAX Autopost: тест</b>'."\n\n".esc_html($url).$html_tail,
                (string)$append['html']
            );
            return self::wrap_html_message_result($mode, $html, $plain, mb_strlen($plain, 'UTF-8'));
        }

        return [
            'mode' => $mode,
            'text' => $plain,
            'plain_fallback' => $plain,
        ];
    }

    private static function build_title_only_text(int $post_id, array $settings): string {
        $override = trim((string)get_post_meta($post_id, self::META_OVERRIDE, true));
        $override = str_replace(["\r\n", "\r"], "\n", $override);
        $append = self::get_append_text_variants($settings);

        if ($override !== '') {
            // Override has priority even in title_only (manual text for this post).
            $text = self::clean_publish_text($override);
            return self::append_plain_tail_preserving_end($text, (string)$append['plain'], $settings);
        }

        $title = self::clean_publish_text((string)get_the_title($post_id));
        return self::append_plain_tail_preserving_end($title, (string)$append['plain'], $settings);
    }

    private static function build_excerpt_plain_text(int $post_id, array $settings): string {
        $title = self::clean_publish_text((string)get_the_title($post_id));
        $excerpt = get_the_excerpt($post_id);
        if ($excerpt === '') {
            $excerpt = wp_strip_all_tags(strip_shortcodes((string)get_post_field('post_content', $post_id)));
        }
        $excerpt = self::clean_publish_text((string)$excerpt);
        $excerpt = wp_trim_words($excerpt, 55, '…');
        $text = trim($title . "\n\n" . $excerpt);
        $append = self::get_append_text_variants($settings);
        return self::append_plain_tail_preserving_end($text, (string)$append['plain'], $settings);
    }

    /**
     * @return array{text:string,is_html:bool}
     */
    private static function build_formatted_text(int $post_id, array $settings): array {
        $override = trim((string)get_post_meta($post_id, self::META_OVERRIDE, true));
        $source = $override !== '' ? $override : (string)get_post_field('post_content', $post_id);
        $source = str_replace(["\r\n", "\r"], "\n", $source);
        $normalized = self::normalize_wp_html_for_max($source);
        // MAX strips unsupported block/break tags; preserve their layout as literal LF.
        $normalized = self::finalize_max_html_text($normalized);
        $title_plain = self::clean_publish_text((string)get_the_title($post_id));
        $title = esc_html($title_plain);
        $body = trim($normalized);

        // Title + strict visual gap before body (same rule as bold plain path).
        if (self::is_bold_title_enabled($settings)) {
            $composed = '<b>' . $title . '</b>';
        } else {
            $composed = $title;
        }
        if ($body !== '') {
            $composed .= "\n\n" . $body;
        }

        $with_fields = self::append_custom_fields_formatted($composed, $post_id, $settings);
        $append = self::get_append_text_variants($settings);
        $base_html = self::finalize_max_html_text($with_fields);
        // Signature remains a separate HTML block with a literal blank line.
        $with_fields = self::append_html_block_for_max($with_fields, (string)$append['html']);
        $with_fields = self::finalize_max_html_text($with_fields);

        $user_max = self::normalize_text_limit(isset($settings['max_text_limit']) ? (int)$settings['max_text_limit'] : self::MAX_TEXT);
        $base_plain = self::clean_publish_text(wp_strip_all_tags($base_html));
        $base_len = self::max_html_visible_length($base_html);
        $total_len = self::max_html_visible_length($with_fields);
        $over_budget = self::is_append_in_limit_enabled($settings)
            ? ($total_len > $user_max)
            : ($base_len > $user_max || $total_len > self::MAX_TEXT);

        if ($over_budget) {
            return [
                'text' => self::append_plain_tail_preserving_end($base_plain, (string)$append['plain'], $settings),
                'is_html' => false,
            ];
        }
        return [
            'text' => self::finalize_max_html_text($with_fields),
            'is_html' => true,
        ];
    }

    private static function append_allowed_html_tags(): array {
        return [
            'a' => ['href' => true, 'title' => true, 'target' => true, 'rel' => true],
            'br' => [],
            'b' => [],
            'strong' => [],
        ];
    }

    private static function get_append_text_variants(array $settings): array {
        $raw = isset($settings['post_append_text']) ? (string)$settings['post_append_text'] : '';
        $raw = trim($raw);
        if ($raw === '') {
            return ['raw' => '', 'html' => '', 'plain' => ''];
        }

        $html = trim((string)wp_kses($raw, self::append_allowed_html_tags()));
        $plain = self::append_html_to_plain_text($html);

        return [
            'raw' => $raw,
            'html' => $html,
            'plain' => $plain,
        ];
    }

    private static function append_html_to_plain_text(string $html): string {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

        // Links → "label\nurl" so plain/fallback still shows both without merging into one word.
        $html = preg_replace_callback('/<a\b([^>]*)>(.*?)<\/a>/is', static function($m) {
            $attrs = (string)($m[1] ?? '');
            $label = self::clean_publish_text(wp_strip_all_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", (string)($m[2] ?? ''))));
            $url = '';

            if (preg_match('/\bhref\s*=\s*(["\'])(.*?)\1/i', $attrs, $href_match)) {
                $url = (string)$href_match[2];
            } elseif (preg_match('/\bhref\s*=\s*([^\s>]+)/i', $attrs, $href_match)) {
                $url = (string)$href_match[1];
            }

            $url = esc_url_raw(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($url === '') {
                return $label;
            }
            if ($label === '' || $label === $url) {
                return $url;
            }

            // Separate label and URL with a blank line in plain mode for readability.
            return $label . "\n\n" . $url;
        }, $html);

        $html = str_replace(['<br>', '<br/>', '<br />'], "\n", (string)$html);
        return self::clean_publish_text(wp_strip_all_tags($html));
    }

    private static function normalize_wp_html_for_max(string $html): string {
        $html = preg_replace('/<!--\s*\/?wp:.*?-->/is', '', $html);
        $html = preg_replace('/<\/?(div|section|article)[^>]*class="[^"]*wp-block[^"]*"[^>]*>/i', '', $html);
        $html = str_replace(['<p>&nbsp;</p>', '<p> </p>'], '', $html);
        $html = self::convert_html_lists_to_text($html);

        $allowed = [
            'b' => [],
            'strong' => [],
            'i' => [],
            'em' => [],
            'del' => [],
            's' => [],
            'ins' => [],
            'u' => [],
            'mark' => [],
            'h1' => [],
            'h2' => [],
            'h3' => [],
            'h4' => [],
            'h5' => [],
            'h6' => [],
            'a' => ['href' => true, 'title' => true, 'target' => true, 'rel' => true],
            'code' => [],
            'pre' => [],
            'br' => [],
            'p' => [],
            'ul' => [],
            'ol' => [],
            'li' => [],
            'blockquote' => [],
        ];

        $html = wp_kses($html, $allowed);
        $html = preg_replace('/<(\/?)p>/i', '<$1p>', $html);
        $html = preg_replace('/(?:<br\s*\/?>\s*){3,}/i', '<br><br>', $html);
        return trim((string)$html);
    }

    private static function convert_html_lists_to_text(string $html): string {
        $html = preg_replace_callback('/<ul[^>]*>(.*?)<\/ul>/is', static function($m) {
            $items = [];
            if (preg_match_all('/<li[^>]*>(.*?)<\/li>/is', (string)$m[1], $li_matches)) {
                foreach ($li_matches[1] as $raw) {
                    $items[] = '• ' . trim(wp_strip_all_tags((string)$raw));
                }
            }
            return !empty($items) ? '<p>' . implode("<br>", $items) . '</p>' : '';
        }, $html);

        $html = preg_replace_callback('/<ol[^>]*>(.*?)<\/ol>/is', static function($m) {
            $items = [];
            if (preg_match_all('/<li[^>]*>(.*?)<\/li>/is', (string)$m[1], $li_matches)) {
                $i = 1;
                foreach ($li_matches[1] as $raw) {
                    $items[] = $i++ . '. ' . trim(wp_strip_all_tags((string)$raw));
                }
            }
            return !empty($items) ? '<p>' . implode("<br>", $items) . '</p>' : '';
        }, $html);

        return $html;
    }

    private static function append_custom_fields_formatted(string $html, int $post_id, array $settings): string {
        if (empty($settings['publish_custom_fields'])) {
            return $html;
        }

        $fields = self::parse_custom_fields_map((string)($settings['custom_fields_map'] ?? ''));
        if (empty($fields)) return $html;

        $lines = [];
        foreach ($fields as $field) {
            $value = get_post_meta($post_id, $field['key'], true);
            if (is_array($value)) $value = wp_json_encode($value, JSON_UNESCAPED_UNICODE);
            $value = self::clean_publish_text((string)$value);
            if ($value === '') continue;
            $safe_value = esc_html($value);
            $safe_label = esc_html((string)$field['label']);
            $lines[] = $safe_label !== '' ? ('<strong>'.$safe_label.':</strong> '.$safe_value) : $safe_value;
        }

        if (empty($lines)) return $html;
        return $html . "\n\n" . implode("\n", $lines);
    }

    private static function build_text(int $post_id, array $settings): string {
        $override = trim((string)get_post_meta($post_id,self::META_OVERRIDE,true));
        $override = str_replace(["\r\n","\r"], "\n", $override);
        $append = self::get_append_text_variants($settings);
        if ($override !== '') {
            $text = self::append_custom_fields($override, $post_id, $settings);
            return self::append_plain_tail_preserving_end($text, (string)$append['plain'], $settings);
        }

        $title = self::clean_publish_text((string)get_the_title($post_id));

        $excerpt = has_excerpt($post_id)
            ? get_the_excerpt($post_id)
            : wp_strip_all_tags(strip_shortcodes((string)get_post_field('post_content',$post_id)));

        $excerpt = self::clean_publish_text((string)$excerpt);
        $max = self::normalize_text_limit(isset($settings['max_text_limit']) ? (int)$settings['max_text_limit'] : self::MAX_TEXT);
        $word_limit = max(20, min(300, (int)floor($max / 8)));
        $excerpt = wp_trim_words($excerpt, $word_limit, '…');

        $base = trim($title . "\n\n" . $excerpt);
        $text = self::append_custom_fields($base, $post_id, $settings);
        return self::append_plain_tail_preserving_end($text, (string)$append['plain'], $settings);
    }

    private static function append_plain_tail_preserving_end(string $base_text, string $append_plain, array $settings): string {
        $append_plain = self::clean_publish_text($append_plain);
        if ($append_plain === '') {
            return self::limit_text($base_text, $settings);
        }

        $user_max = self::normalize_text_limit(isset($settings['max_text_limit']) ? (int)$settings['max_text_limit'] : self::MAX_TEXT);
        $hard_max = self::MAX_TEXT;
        $tail = "\n\n" . $append_plain;
        $tail_len = mb_strlen($tail, 'UTF-8');

        // OFF: limit applies to main text only; append is added fully; hard-cap total at 3900.
        if (!self::is_append_in_limit_enabled($settings)) {
            $base = self::limit_text($base_text, array_merge($settings, ['max_text_limit' => $user_max]));
            $combined = trim($base . $tail);
            return self::limit_text($combined, array_merge($settings, ['max_text_limit' => $hard_max]));
        }

        // ON: user max is the total budget for main + append.
        $base_budget = max(0, $user_max - $tail_len);
        if ($base_budget <= 0) {
            return self::limit_text($append_plain, array_merge($settings, ['max_text_limit' => $user_max]));
        }

        $base = self::limit_text($base_text, array_merge($settings, ['max_text_limit' => $base_budget]));
        return self::limit_text(trim($base . $tail), array_merge($settings, ['max_text_limit' => $user_max]));
    }

    private static function append_custom_fields(string $text, int $post_id, array $settings): string {
        if (empty($settings['publish_custom_fields'])) {
            return self::limit_text($text, $settings);
        }

        $fields = self::parse_custom_fields_map((string)($settings['custom_fields_map'] ?? ''));
        if (empty($fields)) {
            return self::limit_text($text, $settings);
        }

        $lines = [];
        foreach ($fields as $field) {
            $value = get_post_meta($post_id, $field['key'], true);
            if (is_array($value)) {
                $value = wp_json_encode($value, JSON_UNESCAPED_UNICODE);
            }
            $value = self::clean_publish_text((string)$value);
            if ($value === '') {
                continue;
            }

            $lines[] = $field['label'] !== '' ? ($field['label'] . ': ' . $value) : $value;
        }

        if (empty($lines)) {
            return self::limit_text($text, $settings);
        }

        return self::limit_text($text . "\n\n" . implode("\n", $lines), $settings);
    }

    private static function parse_custom_fields_map(string $map): array {
        $rows = preg_split('/\r\n|\r|\n/', trim($map)) ?: [];
        $result = [];

        foreach ($rows as $row) {
            $row = trim((string)$row);
            if ($row === '') {
                continue;
            }

            [$key, $label] = array_pad(explode('|', $row, 2), 2, '');
            $key = sanitize_key(trim((string)$key));
            $label = sanitize_text_field(trim((string)$label));

            if ($key === '') {
                continue;
            }

            $result[] = [
                'key' => $key,
                'label' => $label,
            ];
        }

        return $result;
    }

    private static function limit_text(string $text, array $settings): string {
        $text = self::clean_publish_text($text);
        $max = self::normalize_text_limit(isset($settings['max_text_limit']) ? (int)$settings['max_text_limit'] : self::MAX_TEXT);

        if (mb_strlen($text, 'UTF-8') > $max) {
            $text = rtrim(mb_substr($text, 0, max(1, $max - 1), 'UTF-8')) . '…';
        }

        return $text;
    }

    private static function resolve_image_file(int $post_id, array $settings): ?string {
        $mode = self::normalize_image_source_mode((string)($settings['image_source_mode'] ?? 'post_or_site'));

        if ($mode !== 'site_only') {
            $thumb_id = (int)get_post_thumbnail_id($post_id);
            if ($thumb_id) {
                $file = get_attached_file($thumb_id);
                if (is_string($file) && $file && file_exists($file)) return $file;
            }

            $content = (string)get_post_field('post_content', $post_id);
            if ($content && preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $content, $m)) {
                $src = (string)$m[1];
                $u = wp_upload_dir();
                if (!empty($u['baseurl']) && !empty($u['basedir']) && str_starts_with($src, (string)$u['baseurl'])) {
                    $path = wp_normalize_path(str_replace((string)$u['baseurl'], (string)$u['basedir'], $src));
                    if (file_exists($path)) return $path;
                }
            }
        }

        if ($mode !== 'post_only') {
            $site_icon_id = (int)get_option('site_icon');
            if ($site_icon_id) {
                $file = get_attached_file($site_icon_id);
                if (is_string($file) && $file && file_exists($file)) return $file;
            }
        }

        return null;
    }

    private static function log(string $step, int $http, int $post_id, string $msg): void {
        $logs = get_option(self::LOG_OPT, []);
        $logs = is_array($logs) ? $logs : [];

        array_unshift($logs, [
            'time'=>time(),
            'post_id'=>$post_id,
            'step'=>$step,
            'http'=>$http,
            'msg'=>self::short($msg),
        ]);

        if (count($logs) > self::LOG_LIMIT) $logs = array_slice($logs, 0, self::LOG_LIMIT);
        update_option(self::LOG_OPT, $logs, false);
    }

    private static function short(string $s): string {
        $s = trim(preg_replace('/\s+/', ' ', $s));
        if (mb_strlen($s) > 320) $s = mb_substr($s, 0, 320) . '…';
        return $s;
    }

    /* ================= 1.12.0 queue / send / CLI ================= */

    private static function batch_per_run(): int {
        $s = self::get_settings();
        $n = (int) ($s['batch_per_run'] ?? self::BATCH_LIMIT);
        return max(1, min(self::BATCH_PER_RUN_MAX, $n));
    }

    private static function send_interval_sec(): int {
        $s = self::get_settings();
        $n = (int) ($s['send_interval_sec'] ?? 3);
        return max(0, min(60, $n));
    }

    public static function set_worker_enabled(bool $on): void {
        update_option(self::WORKER_ENABLED_OPT, $on ? 1 : 0, false);
        if ($on) {
            self::ensure_cron_scheduled();
        }
        self::clear_queue_count_cache();
    }

    /**
     * Send one published post now. Bypasses the worker switch.
     *
     * @param array{force?:bool,dry_run?:bool} $args
     * @return array{status:string,reason:string,message:string,results:array,post_id:int,retry_after?:int}
     */
    public static function send_post_now(int $post_id, array $args = []): array {
        $force = !empty($args['force']);
        $dry_run = !empty($args['dry_run']);
        $post_id = (int) $post_id;

        $fail = static function (string $reason, string $message) use ($post_id): array {
            return [
                'status' => 'error',
                'reason' => $reason,
                'message' => $message,
                'results' => [],
                'post_id' => $post_id,
            ];
        };

        if ($post_id <= 0) {
            return $fail('not_found', 'Пост не найден');
        }
        $post = get_post($post_id);
        if (!$post) {
            return $fail('not_found', 'Пост не найден');
        }
        if ($post->post_status !== 'publish') {
            return $fail('not_published', 'Можно отправлять только опубликованные материалы');
        }
        if (!self::is_supported_post_type($post->post_type)) {
            return $fail('unsupported_type', 'Тип записи не поддерживается');
        }
        if ((int) get_post_meta($post_id, self::META_DISABLE, true) === 1) {
            return $fail('disabled', 'Отключено в метабоксе.');
        }

        $current = (string) get_post_meta($post_id, self::META_STATUS, true);
        if (!$force && in_array($current, ['sent', 'partial_success'], true)) {
            $prev_results = get_post_meta($post_id, self::META_TARGET_RESULTS, true);
            return [
                'status' => 'skipped',
                'reason' => 'already_sent',
                'message' => 'Уже отправлено. Повтор без --force не уходит в MAX.',
                'results' => is_array($prev_results) ? $prev_results : [],
                'post_id' => $post_id,
            ];
        }

        if ($dry_run) {
            return [
                'status' => 'dry_run',
                'reason' => 'dry_run',
                'message' => 'Ничего не отправлено и мета не изменена.',
                'results' => [],
                'post_id' => $post_id,
            ];
        }

        $lock_key = 'krv_max_send_lock_' . $post_id;
        if (!self::acquire_named_lock($lock_key, self::SEND_LOCK_TTL)) {
            return [
                'status' => 'skipped',
                'reason' => 'locked',
                'message' => 'Этот пост уже отправляется.',
                'results' => [],
                'post_id' => $post_id,
            ];
        }

        try {
            $res = self::send($post_id, $force);
            $res['post_id'] = $post_id;
            if (!isset($res['reason'])) {
                $res['reason'] = (string) ($res['status'] ?? 'error');
            }
            self::apply_send_outcome($post_id, $res);
            if (($res['status'] ?? '') === 'success') {
                $res['status'] = 'sent';
                $res['reason'] = 'sent';
            }
            return $res;
        } finally {
            self::release_named_lock($lock_key);
        }
    }

    /**
     * Persist the same queue meta process_queue() used to write inline.
     * already_sent on an existing sent/partial_success post writes nothing.
     *
     * @param array{status?:string,reason?:string,message?:string,results?:array,retry_after?:int} $res
     */
    private static function apply_send_outcome(int $post_id, array $res): void {
        $status = (string) ($res['status'] ?? 'error');
        $reason = (string) ($res['reason'] ?? '');

        if ($status === 'dry_run' || ($status === 'skipped' && $reason === 'locked')) {
            return;
        }

        if ($status === 'skipped' && $reason === 'already_sent') {
            $current = (string) get_post_meta($post_id, self::META_STATUS, true);
            if ($current === 'sent' || $current === 'partial_success') {
                return;
            }
            // Queued, but the content hash matches a delivery we already made.
            update_post_meta($post_id, self::META_STATUS, 'sent');
            delete_post_meta($post_id, self::META_ERROR);
            delete_post_meta($post_id, self::META_ATTEMPTS);
            delete_post_meta($post_id, self::META_NEXTTRY);
            delete_post_meta($post_id, self::META_QUEUEDAT);
            delete_post_meta($post_id, self::META_QSTAMP);
            self::clear_queue_count_cache();
            return;
        }

        if ($status === 'rate_limited') {
            $delay = (int) ($res['retry_after'] ?? 0);
            if ($delay <= 0) {
                $attempts_now = (int) get_post_meta($post_id, self::META_ATTEMPTS, true);
                $delay = self::retry_delay($attempts_now + 1) ?? (int) self::$backoff[0];
            }
            update_post_meta($post_id, self::META_STATUS, 'queued');
            update_post_meta($post_id, self::META_NEXTTRY, time() + $delay);
            update_post_meta($post_id, self::META_ERROR, (string) ($res['message'] ?? 'HTTP 429'));
            if ((string) get_post_meta($post_id, self::META_QSTAMP, true) === '') {
                update_post_meta($post_id, self::META_QSTAMP, self::current_install_stamp());
            }
            self::clear_queue_count_cache();
            return;
        }

        if (isset($res['results']) && is_array($res['results'])) {
            update_post_meta($post_id, self::META_TARGET_RESULTS, $res['results']);
        }

        if ($status === 'success' || $status === 'sent') {
            update_post_meta($post_id, self::META_STATUS, 'sent');
            delete_post_meta($post_id, self::META_ERROR);
            delete_post_meta($post_id, self::META_ATTEMPTS);
            delete_post_meta($post_id, self::META_NEXTTRY);
            delete_post_meta($post_id, self::META_QUEUEDAT);
            delete_post_meta($post_id, self::META_QSTAMP);
            self::clear_queue_count_cache();
            return;
        }

        if ($status === 'partial_success') {
            update_post_meta($post_id, self::META_STATUS, 'partial_success');
            update_post_meta($post_id, self::META_ERROR, (string) ($res['message'] ?? ''));
            delete_post_meta($post_id, self::META_ATTEMPTS);
            delete_post_meta($post_id, self::META_NEXTTRY);
            delete_post_meta($post_id, self::META_QUEUEDAT);
            delete_post_meta($post_id, self::META_QSTAMP);
            self::clear_queue_count_cache();
            return;
        }

        $attempts = (int) get_post_meta($post_id, self::META_ATTEMPTS, true);
        $attempts++;
        update_post_meta($post_id, self::META_ATTEMPTS, $attempts);
        update_post_meta($post_id, self::META_ERROR, (string) ($res['message'] ?? 'Ошибка отправки'));
        $delay = self::retry_delay($attempts);
        if ($delay === null) {
            update_post_meta($post_id, self::META_STATUS, 'error');
            update_post_meta($post_id, self::META_NEXTTRY, 0);
        } else {
            update_post_meta($post_id, self::META_STATUS, 'queued');
            update_post_meta($post_id, self::META_NEXTTRY, time() + $delay);
            if ((string) get_post_meta($post_id, self::META_QSTAMP, true) === '') {
                update_post_meta($post_id, self::META_QSTAMP, self::current_install_stamp());
            }
        }
        self::clear_queue_count_cache();
    }

    /**
     * Atomic lock. INSERT IGNORE because WP 6.6 add_option() updates on duplicate and is not a mutex.
     * External object cache uses wp_cache_add in the transient group.
     */
    private static function acquire_named_lock(string $key, int $ttl): bool {
        $ttl = max(1, $ttl);
        if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
            $existing = wp_cache_get($key, 'transient');
            if ($existing !== false && $existing !== null) {
                return false;
            }
            return (bool) wp_cache_add($key, 1, 'transient', $ttl);
        }

        global $wpdb;
        $name = '_transient_' . $key;
        $timeout_name = '_transient_timeout_' . $key;
        $now = time();

        $timeout = get_option($timeout_name, false);
        $held = get_option($name, false);
        if ($held !== false) {
            $expires = $timeout === false ? 0 : (int) $timeout;
            if ($expires > $now) {
                return false;
            }
            delete_option($name);
            delete_option($timeout_name);
        }

        // INSERT IGNORE is the mutex. add_option() updates an existing row and is not atomic here.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
            $name,
            '1',
            'off'
        ));
        if (!$inserted) {
            return false;
        }

        $expires_at = (string) ($now + $ttl);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)
             ON DUPLICATE KEY UPDATE option_value = %s",
            $timeout_name,
            $expires_at,
            'off',
            $expires_at
        ));
        self::forget_option_cache($name);
        self::forget_option_cache($timeout_name);
        return true;
    }

    private static function renew_named_lock(string $key, int $ttl): void {
        $ttl = max(1, $ttl);
        if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
            wp_cache_set($key, 1, 'transient', $ttl);
            return;
        }
        update_option('_transient_timeout_' . $key, time() + $ttl, false);
    }

    private static function release_named_lock(string $key): void {
        if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
            wp_cache_delete($key, 'transient');
        }
        delete_transient($key);
    }

    private static function forget_option_cache(string $name): void {
        wp_cache_delete($name, 'options');
        $notoptions = wp_cache_get('notoptions', 'options');
        if (is_array($notoptions) && isset($notoptions[$name])) {
            unset($notoptions[$name]);
            wp_cache_set('notoptions', $notoptions, 'options');
        }
    }

    /**
     * @return int[]
     */
    private static function queue_all_published_ids(): array {
        $override = apply_filters('krv_max_autopost_queue_all_candidate_ids', null);
        if (is_array($override)) {
            $out = [];
            foreach ($override as $id) {
                $id = (int) $id;
                if ($id <= 0) {
                    continue;
                }
                $st = (string) get_post_meta($id, self::META_STATUS, true);
                if (in_array($st, ['queued', 'sent', 'partial_success'], true)) {
                    continue;
                }
                $out[] = $id;
            }
            return $out;
        }

        $posts = get_posts([
            'post_type' => self::supported_post_types(),
            'post_status' => 'publish',
            'numberposts' => self::REQUEUE_BATCH,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'DESC',
            'meta_query' => [
                'relation' => 'OR',
                ['key' => self::META_STATUS, 'compare' => 'NOT EXISTS'],
                [
                    'key' => self::META_STATUS,
                    'value' => ['queued', 'sent', 'partial_success'],
                    'compare' => 'NOT IN',
                ],
            ],
        ]);
        return array_values(array_map('intval', is_array($posts) ? $posts : []));
    }

    /**
     * @return int[]
     */
    private static function requeue_candidate_ids(): array {
        $override = apply_filters('krv_max_autopost_requeue_candidate_ids', null);
        if (is_array($override)) {
            return array_values(array_filter(array_map('intval', $override)));
        }
        $posts = get_posts([
            'post_type' => self::supported_post_types(),
            'post_status' => 'publish',
            'numberposts' => self::REQUEUE_BATCH,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'DESC',
        ]);
        return array_values(array_map('intval', is_array($posts) ? $posts : []));
    }

    /**
     * @return array{counts:array<string,int>,will_requeue:int,will_requeue_if_include_sent:int,targets:int,messages:int,messages_if_include_sent:int,batch:int}
     */
    private static function requeue_published_preview(): array {
        $counts = [
            'sent' => 0,
            'partial_success' => 0,
            'error' => 0,
            'queued' => 0,
            'none' => 0,
            'other' => 0,
            'disabled' => 0,
        ];
        $will = 0;
        $will_all = 0;
        foreach (self::requeue_candidate_ids() as $post_id) {
            if ((int) get_post_meta($post_id, self::META_DISABLE, true) === 1) {
                $counts['disabled']++;
                continue;
            }
            $st = (string) get_post_meta($post_id, self::META_STATUS, true);
            if ($st === '') {
                $counts['none']++;
            } elseif (isset($counts[$st])) {
                $counts[$st]++;
            } else {
                $counts['other']++;
            }
            $will_all++;
            if ($st !== 'sent' && $st !== 'partial_success') {
                $will++;
            }
        }
        $targets = count(self::target_chat_ids(self::get_settings()));
        return [
            'counts' => $counts,
            'will_requeue' => $will,
            'will_requeue_if_include_sent' => $will_all,
            'targets' => $targets,
            'messages' => $will * $targets,
            'messages_if_include_sent' => $will_all * $targets,
            'batch' => self::REQUEUE_BATCH,
        ];
    }

    /**
     * @return array{requeued:int,skipped_disabled:int,skipped_sent:int}
     */
    private static function requeue_published_execute(bool $include_sent): array {
        $requeued = 0;
        $skipped_disabled = 0;
        $skipped_sent = 0;
        foreach (self::requeue_candidate_ids() as $post_id) {
            if ((int) get_post_meta($post_id, self::META_DISABLE, true) === 1) {
                $skipped_disabled++;
                continue;
            }
            $st = (string) get_post_meta($post_id, self::META_STATUS, true);
            if (!$include_sent && ($st === 'sent' || $st === 'partial_success')) {
                $skipped_sent++;
                continue;
            }
            self::requeue_post_with_current_settings($post_id, 'Requeue published batch with current settings');
            $requeued++;
        }
        if ($requeued > 0) {
            self::trigger_queue_worker();
        }
        self::clear_queue_count_cache();
        return [
            'requeued' => $requeued,
            'skipped_disabled' => $skipped_disabled,
            'skipped_sent' => $skipped_sent,
        ];
    }

    private static function render_requeue_preview(int $targets_n): void {
        $preview = self::requeue_published_preview();
        $c = $preview['counts'];
        echo '<div style="max-width:980px;background:#fff;border:1px solid #dcdcde;border-left:4px solid #dba617;padding:14px;margin:0 0 16px;">';
        echo '<h2 style="margin-top:0;">Переочередь published — просмотр, ничего ещё не изменено</h2>';
        echo '<p>Пачка до '.esc_html((string) $preview['batch']).' последних опубликованных. Целей (chat ID): <strong>'.esc_html((string) $targets_n).'</strong>.</p>';
        echo '<ul style="margin-top:0;">';
        echo '<li>sent: '.esc_html((string) $c['sent']).'</li>';
        echo '<li>partial_success: '.esc_html((string) $c['partial_success']).'</li>';
        echo '<li>error: '.esc_html((string) $c['error']).'</li>';
        echo '<li>queued: '.esc_html((string) $c['queued']).'</li>';
        echo '<li>без статуса: '.esc_html((string) $c['none']).'</li>';
        echo '<li>другие статусы: '.esc_html((string) $c['other']).'</li>';
        echo '<li>пропуск «Не отправлять»: '.esc_html((string) $c['disabled']).'</li>';
        echo '</ul>';
        echo '<p>Без «включая уже отправленные»: <strong>'.esc_html((string) $preview['will_requeue']).'</strong> постов, ориентир <strong>'.esc_html((string) $preview['messages']).'</strong> сообщений в MAX.</p>';
        echo '<p>Если включить уже отправленные: <strong>'.esc_html((string) $preview['will_requeue_if_include_sent']).'</strong> постов, ориентир <strong>'.esc_html((string) $preview['messages_if_include_sent']).'</strong> сообщений. Старый <code>_krv_max_sent_hash</code> сохранится в <code>_krv_max_sent_hash_prev</code>.</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('krv_max_requeue_published_execute');
        echo '<input type="hidden" name="action" value="krv_max_requeue_published_current_settings">';
        echo '<p><label><input type="checkbox" name="krv_max_requeue_include_sent" value="1"> включая уже отправленные (sent и partial_success)</label></p>';
        echo '<p><label><input type="checkbox" name="krv_max_requeue_confirm" value="1"> Да, переотправить</label></p>';
        submit_button('Выполнить переочередь', 'primary', 'submit', false);
        echo '</form>';
        echo '<p class="description">Без обеих отметок ничего не меняется. Чекбокса «Да, переотправить» и отдельного nonce достаточно: одного JS confirm нет.</p>';
        echo '</div>';
    }

    /**
     * @return array{queued:int,oldest:int}
     */
    private static function queue_stuck_snapshot(bool $cached = true): array {
        if ($cached) {
            $hit = get_transient('krv_max_queue_stuck');
            if (is_array($hit) && isset($hit['queued'], $hit['oldest'])) {
                return ['queued' => (int) $hit['queued'], 'oldest' => (int) $hit['oldest']];
            }
        }
        $q = new WP_Query([
            'post_type' => self::supported_post_types(),
            'post_status' => 'any',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'no_found_rows' => false,
            'ignore_sticky_posts' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            'meta_key' => self::META_QUEUEDAT,
            'orderby' => 'meta_value_num',
            'order' => 'ASC',
            'meta_query' => [
                ['key' => self::META_STATUS, 'value' => 'queued'],
            ],
        ]);
        $count = (int) $q->found_posts;
        $oldest = 0;
        if (!empty($q->posts)) {
            $oldest = (int) get_post_meta((int) $q->posts[0], self::META_QUEUEDAT, true);
        }
        wp_reset_postdata();
        $snap = ['queued' => $count, 'oldest' => $oldest];
        set_transient('krv_max_queue_stuck', $snap, 60);
        return $snap;
    }

    private static function format_wait(int $seconds): string {
        $seconds = max(0, $seconds);
        $hours = intdiv($seconds, 3600);
        $mins = intdiv($seconds % 3600, 60);
        return $hours . ' ч ' . $mins . ' мин';
    }

    /**
     * @return string[] HTML chunks, not dismissible while the condition holds.
     */
    private static function stuck_queue_notices(): array {
        $snap = self::queue_stuck_snapshot(true);
        return self::render_stuck_notices(self::is_worker_enabled(), (int) $snap['queued'], (int) $snap['oldest']);
    }

    /**
     * @return string[]
     */
    private static function render_stuck_notices(bool $worker_on, int $queued, int $oldest): array {
        if ($queued <= 0) {
            return [];
        }
        $age = $oldest > 0 ? max(0, time() - $oldest) : 0;
        $when = $oldest > 0 ? wp_date('d.m H:i', $oldest) : '';
        $wait = $oldest > 0 ? self::format_wait($age) : 'без даты';
        $queue_url = admin_url('admin.php?page=krv-max-autopost&tab=queue');
        $out = [];

        if (!$worker_on) {
            $enable = wp_nonce_url(
                admin_url('admin-post.php?action=krv_max_worker_enable'),
                'krv_max_worker_enable'
            );
            $html = '<div class="notice notice-warning"><p><strong>Автоворкер выключен:</strong> в очереди '
                . esc_html((string) $queued) . ' постов, самый старый ждёт '
                . esc_html($wait);
            if ($when !== '') {
                $html .= ' (с ' . esc_html($when) . ')';
            }
            $html .= '. <a class="button button-primary" href="' . esc_url($enable) . '">Включить автоворкер</a> ';
            $html .= '<a href="' . esc_url($queue_url) . '">Открыть очередь</a></p></div>';
            $out[] = $html;
            return $out;
        }

        if ($oldest > 0 && $age > self::CRON_STALE_SEC) {
            $html = '<div class="notice notice-warning"><p><strong>Очередь стоит:</strong> автоворкер включён, но самый старый пост ждёт '
                . esc_html($wait) . ' (с ' . esc_html($when) . '), в очереди '
                . esc_html((string) $queued) . '. Похоже, WP-Cron не запускается. ';
            $html .= '<a href="' . esc_url($queue_url) . '">Открыть очередь</a></p></div>';
            $out[] = $html;
        }
        return $out;
    }

    /**
     * @return array<string,int|string>
     */
    public static function cli_status(): array {
        $s = self::get_settings();
        $oldest = self::oldest_queued_at_uncached();
        $age = $oldest > 0 ? max(0, time() - $oldest) : 0;
        $next = wp_next_scheduled(self::CRON_HOOK);
        $token = self::token($s);
        $chat = self::chat_id($s);
        return [
            'version' => self::VERSION,
            'worker' => self::is_worker_enabled() ? 'on' : 'off',
            'batch_per_run' => self::batch_per_run(),
            'send_interval_sec' => self::send_interval_sec(),
            'queued' => self::queue_status_count('queued'),
            'error' => self::queue_status_count('error'),
            'partial_success' => self::queue_status_count('partial_success'),
            'sent' => self::queue_status_count('sent'),
            'oldest_queued_at' => $oldest > 0 ? wp_date('Y-m-d H:i:s', $oldest) : '',
            'oldest_queued_age_sec' => $age,
            'oldest_queued_age' => $oldest > 0 ? self::format_wait($age) : '',
            'next_cron' => $next ? wp_date('Y-m-d H:i:s', (int) $next) : '',
            'next_cron_ts' => $next ? (int) $next : 0,
            'disable_wp_cron' => (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) ? 'yes' : 'no',
            'cutoff' => (int) get_option(self::CUTOFF_OPT, 0),
            'stamp' => (string) get_option(self::INSTALL_STAMP_OPT, ''),
            'targets' => count(self::target_chat_ids($s)),
            'token' => self::mask_secret($token),
            'chat_id' => self::mask_chat_id_for_log($chat),
        ];
    }

    private static function oldest_queued_at_uncached(): int {
        $q = new WP_Query([
            'post_type' => self::supported_post_types(),
            'post_status' => 'any',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            'meta_key' => self::META_QUEUEDAT,
            'orderby' => 'meta_value_num',
            'order' => 'ASC',
            'meta_query' => [
                ['key' => self::META_STATUS, 'value' => 'queued'],
            ],
        ]);
        $oldest = 0;
        if (!empty($q->posts)) {
            $oldest = (int) get_post_meta((int) $q->posts[0], self::META_QUEUEDAT, true);
        }
        wp_reset_postdata();
        return $oldest;
    }

    private static function mask_secret(string $value): string {
        $value = trim($value);
        $len = strlen($value);
        if ($value === '') {
            return '[empty]';
        }
        if ($len <= 4) {
            return str_repeat('*', $len);
        }
        if ($len <= 8) {
            return substr($value, 0, 1) . str_repeat('*', max(1, $len - 2)) . substr($value, -1);
        }
        return substr($value, 0, 2) . str_repeat('*', max(1, $len - 4)) . substr($value, -2);
    }

    /**
     * @return array<int,array{ID:int,title:string,status:string,queued_at:string,next_try:string,attempts:int,error:string}>
     */
    public static function cli_queue_rows(string $status, int $limit): array {
        $allowed = ['queued', 'error', 'partial_success', 'sent', 'all', ''];
        if (!in_array($status, $allowed, true)) {
            $status = 'queued';
        }
        $limit = max(1, min(500, $limit > 0 ? $limit : 50));
        $args = [
            'post_type' => self::supported_post_types(),
            'post_status' => 'any',
            'posts_per_page' => $limit,
            'orderby' => 'ID',
            'order' => 'DESC',
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
        ];
        if ($status !== '' && $status !== 'all') {
            $args['meta_query'] = [
                ['key' => self::META_STATUS, 'value' => $status],
            ];
        }
        $q = new WP_Query($args);
        $rows = [];
        foreach ($q->posts as $p) {
            $id = (int) (is_object($p) ? $p->ID : $p);
            $queued_at = (int) get_post_meta($id, self::META_QUEUEDAT, true);
            $next = (int) get_post_meta($id, self::META_NEXTTRY, true);
            $rows[] = [
                'ID' => $id,
                'title' => (string) get_the_title($id),
                'status' => (string) get_post_meta($id, self::META_STATUS, true),
                'queued_at' => $queued_at ? wp_date('Y-m-d H:i:s', $queued_at) : '',
                'next_try' => $next ? wp_date('Y-m-d H:i:s', $next) : '',
                'attempts' => (int) get_post_meta($id, self::META_ATTEMPTS, true),
                'error' => (string) get_post_meta($id, self::META_ERROR, true),
            ];
        }
        wp_reset_postdata();
        return $rows;
    }
}

KRV_MAX_Autopost::init();

register_activation_hook(__FILE__, ['KRV_MAX_Autopost', 'activate']);
register_deactivation_hook(__FILE__, ['KRV_MAX_Autopost', 'deactivate']);

if (defined('WP_CLI') && WP_CLI) {
    require_once __DIR__ . '/includes/class-krv-max-cli.php';
    KRV_MAX_CLI::register();
}
