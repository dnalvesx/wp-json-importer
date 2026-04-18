<?php
/**
 * Uninstall handler for WP JSON Importer.
 *
 * Runs when the user deletes the plugin via the WordPress admin.
 * Cleans up every persistent artifact created by the plugin:
 *   - Job queue options (wpji_import_job_*, wpji_import_job_index)
 *   - Per-user transients (wpji_current_import_file_*, wpji_current_import_row_count_*)
 *   - Concurrency lock transients (wpji_job_lock_*)
 *   - Rate-limit transients (wpji_rl_*)
 *   - Scheduled cron events (wpji_process_queue)
 *   - Log files in WP_CONTENT_DIR/private/wpji-logs and uploads/wpji-logs
 *   - Stranded temp files in sys_get_temp_dir() prefixed wpji_import_
 */

declare(strict_types=1);

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

// ── 1. Delete options & transients matching our prefixes ──────
$prefixes = [
    'wpji_import_job_',
    '_transient_wpji_current_import_',
    '_transient_timeout_wpji_current_import_',
    '_transient_wpji_job_lock_',
    '_transient_timeout_wpji_job_lock_',
    '_transient_wpji_rl_',
    '_transient_timeout_wpji_rl_',
];

foreach ($prefixes as $prefix) {
    $like = $wpdb->esc_like($prefix) . '%';
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
        $like
    ));
}

// Single options (no prefix wildcard)
delete_option('wpji_import_job_index');

// ── 2. Multisite: clean network transients too ─────────────────
if (is_multisite()) {
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s",
        '_site_transient_wpji_%'
    ));
}

// ── 3. Unschedule cron events ──────────────────────────────────
$timestamp = wp_next_scheduled('wpji_process_queue');
while ($timestamp) {
    wp_unschedule_event($timestamp, 'wpji_process_queue');
    $timestamp = wp_next_scheduled('wpji_process_queue');
}
wp_clear_scheduled_hook('wpji_process_queue');

// ── 4. Remove log directories ──────────────────────────────────
$logDirs = [
    WP_CONTENT_DIR . '/private/wpji-logs',
    trailingslashit(wp_upload_dir()['basedir']) . 'wpji-logs',
];

foreach ($logDirs as $dir) {
    if (is_dir($dir)) {
        wpji_recursive_rmdir($dir);
    }
}

// Also remove the parent /private dir if we created it and it's now empty
$privateRoot = WP_CONTENT_DIR . '/private';
if (is_dir($privateRoot) && count(scandir($privateRoot)) === 2) {
    @rmdir($privateRoot);
}

// ── 5. Clean up stranded temp import files ─────────────────────
$tempDir = sys_get_temp_dir();
$stranded = glob(trailingslashit($tempDir) . 'wpji_import_*') ?: [];
foreach ($stranded as $file) {
    if (is_file($file)) {
        @unlink($file);
    }
}

/**
 * Recursively delete a directory and all its contents.
 * Stays within the given path — never follows symlinks.
 */
function wpji_recursive_rmdir(string $dir): void
{
    $real = realpath($dir);
    if ($real === false) {
        return;
    }

    // Safety: never recurse into something that resolves outside WP_CONTENT_DIR
    $contentDir = realpath(WP_CONTENT_DIR);
    if ($contentDir === false || !str_starts_with($real, $contentDir)) {
        return;
    }

    $items = scandir($real);
    if ($items === false) {
        return;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $real . DIRECTORY_SEPARATOR . $item;
        if (is_link($path)) {
            @unlink($path); // delete the symlink itself, do not recurse
        } elseif (is_dir($path)) {
            wpji_recursive_rmdir($path);
        } else {
            @unlink($path);
        }
    }

    @rmdir($real);
}
