<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
global $wpdb;
foreach (['aec_results', 'aec_whitelist', 'aec_keys'] as $name) {
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}$name");
}
wp_clear_scheduled_hook('aec_cleanup');
delete_option('aec_settings');
delete_option('aec_version');
delete_transient('aec_duplicates');
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_aec\_dns\_%' OR option_name LIKE '\_transient\_timeout\_aec\_dns\_%'");
