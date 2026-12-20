<?php

/**
 * Removes all data stored by Prozen AI Provider when the plugin is deleted.
 *
 * @package ProzenAiProvider
 */

declare(strict_types=1);

namespace ProzenAiProvider;

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * Deletes the plugin options and transients of the current site.
 *
 * @return void
 */
$prozen_ai_cleanup_site = static function (): void {
    global $wpdb;

    delete_option('prozen_ai_settings');

    delete_transient('prozen_ai_should_refresh_models');
    delete_transient('prozen_ai_refresh_notice');

    // Model cache transient keys contain a hash, so they are removed by prefix.
    $prozen_ai_patterns = [
        $wpdb->esc_like('_transient_prozen_ai_') . '%',
        $wpdb->esc_like('_transient_timeout_prozen_ai_') . '%',
    ];

    foreach ($prozen_ai_patterns as $prozen_ai_pattern) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-off cleanup on uninstall; the table name is trusted and the pattern is prepared.
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $prozen_ai_pattern));
    }
};

if (is_multisite()) {
    $prozen_ai_site_ids = get_sites(['fields' => 'ids', 'number' => 0]);

    foreach ($prozen_ai_site_ids as $prozen_ai_site_id) {
        switch_to_blog((int) $prozen_ai_site_id);
        $prozen_ai_cleanup_site();
        restore_current_blog();
    }
} else {
    $prozen_ai_cleanup_site();
}
