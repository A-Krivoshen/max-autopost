<?php
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

delete_option('krv_max_autopost');
delete_option('krv_max_autopost_logs');
delete_option('krv_max_autopost_ver');
delete_option('krv_max_autopost_queue_cutoff');
delete_option('krv_max_autopost_install_stamp');
delete_option('krv_max_autopost_worker_enabled');
delete_option('krv_max_autopost_upgrade_notice');

global $wpdb;
// Uninstall removes this plugin's rows. There is nothing left to cache.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query($wpdb->prepare(
    "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
    $wpdb->esc_like('_krv_max_') . '%'
));
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query($wpdb->prepare(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
    $wpdb->esc_like('_transient_krv_max_') . '%'
));
$wpdb->query($wpdb->prepare(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
    $wpdb->esc_like('_transient_timeout_krv_max_') . '%'
));
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

$krv_max_upload = function_exists('wp_upload_dir') ? wp_upload_dir(null, false) : null;
if (is_array($krv_max_upload) && empty($krv_max_upload['error']) && !empty($krv_max_upload['basedir'])) {
    $krv_max_dir = trailingslashit((string)$krv_max_upload['basedir']) . 'krv-max-autopost';
    if (is_dir($krv_max_dir)) {
        foreach (glob($krv_max_dir . '/ca-combined-*.pem') ?: [] as $krv_max_file) {
            if (is_file($krv_max_file)) {
                wp_delete_file($krv_max_file);
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- empty cache directory after its files are gone.
        @rmdir($krv_max_dir);
    }
}
