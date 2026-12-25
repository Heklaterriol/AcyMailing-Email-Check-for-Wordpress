<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
global $wpdb;
foreach (['aec_results', 'aec_whitelist', 'aec_keys', 'aec_log'] as $name) {
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}$name");
}
foreach (['aec_cleanup', 'aec_scheduled_scan', 'aec_scheduled_step'] as $hook) {
    wp_unschedule_hook($hook);
}
delete_option('aec_settings');
delete_option('aec_version');
delete_transient('aec_duplicates');
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_aec\_dns\_%' OR option_name LIKE '\_transient\_timeout\_aec\_dns\_%'");
