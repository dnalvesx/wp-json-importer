<?php
declare(strict_types=1);

namespace Ftd\ImportadorObras\Common;

class Sanitizer
{
    public static function parseBoolean(string $value): int
    {
        $normalized = strtoupper(trim($value));
        return in_array($normalized, ['SIM', 'S', '1', 'TRUE', 'YES'], true) ? 1 : 0;
    }

    public static function cleanHtml(string $html): string
    {
        $html = preg_replace('/\s+/', ' ', trim($html));
        return wp_kses_post($html);
    }

    public static function formatTerms(string $terms): array
    {
        if (empty(trim($terms))) {
            return [];
        }
        $normalized = str_replace(';', ',', $terms);
        $array = array_map('trim', explode(',', $normalized));
        return array_values(array_filter($array, fn($val) => $val !== ''));
    }

    public static function formatRelationships(string $ids): array
    {
        $array = self::formatTerms($ids);
        return array_map('intval', $array);
    }

    /**
     * Find a taxonomy term by name, or create it if it doesn't exist.
     *
     * @param string $termName  The term name to look up/create
     * @param string $taxonomy  The taxonomy slug
     * @return int              The term ID, or 0 on failure
     */
    public static function resolveOrCreateTerm(string $termName, string $taxonomy): int
    {
        $termName = trim($termName);
        if ($termName === '') {
            return 0;
        }

        $existing = term_exists($termName, $taxonomy);

        if ($existing !== null && $existing !== 0) {
            return is_array($existing) ? (int) $existing['term_id'] : (int) $existing;
        }

        $result = wp_insert_term($termName, $taxonomy);

        if (is_wp_error($result)) {
            // Term might already exist under a different slug
            $fallback = get_term_by('name', $termName, $taxonomy);
            return $fallback ? (int) $fallback->term_id : 0;
        }

        return (int) $result['term_id'];
    }

    /**
     * Download an image from a URL and attach it to a post.
     *
     * Features:
     *  - URL deduplication: if the same URL was already sideloaded, reuses
     *    the existing attachment instead of downloading again.
     *  - Placeholder detection: rejects tiny fallback images (< 15KB)
     *    that are commonly returned when the real image is missing on the
     *    source server.
     *  - Source tracking: stores the original URL as `_ftd_source_url`
     *    post meta on the attachment for auditing and dedup.
     *
     * @param string $url    The image URL to sideload
     * @param int    $postId The post to attach the image to
     * @return int           The attachment ID, or 0 on failure/skip
     */
    public static function sideloadImage(string $url, int $postId): int
    {
        if (empty($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            return 0;
        }

        if (!self::isUrlAllowed($url)) {
            return 0;
        }

        // ── 1. Dedup: check if this exact URL was already sideloaded ──
        $normalizedUrl = self::normalizeImageUrl($url);
        $existing = self::findAttachmentBySourceUrl($normalizedUrl);
        if ($existing > 0) {
            return $existing;
        }

        // ── 2. Sideload ──
        if (!function_exists('media_sideload_image')) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }

        $attachmentId = media_sideload_image($url, $postId, null, 'id');

        if (is_wp_error($attachmentId)) {
            return 0;
        }

        $attachmentId = (int) $attachmentId;

        // ── 3. Placeholder detection: reject tiny fallback images ──
        $filePath = get_attached_file($attachmentId);
        if ($filePath && file_exists($filePath)) {
            $fileSize = filesize($filePath);

            // Images under 15 KB are almost certainly server-generated
            // fallback/placeholder images (typically 800×600 at ~10 KB).
            // Real book covers, banners etc. are always much larger.
            if ($fileSize !== false && $fileSize < 15 * 1024) {
                // Delete the attachment and its file — it's a placeholder
                wp_delete_attachment($attachmentId, true);
                return 0;
            }
        }

        // ── 4. Store source URL for future dedup ──
        update_post_meta($attachmentId, '_ftd_source_url', $normalizedUrl);

        return $attachmentId;
    }

    /**
     * Find an existing attachment that was previously sideloaded from
     * the given URL (tracked via _ftd_source_url meta).
     */
    private static function findAttachmentBySourceUrl(string $normalizedUrl): int
    {
        global $wpdb;

        $id = $wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta}
              WHERE meta_key = '_ftd_source_url'
                AND meta_value = %s
              LIMIT 1",
            $normalizedUrl
        ));

        if ($id === null) {
            return 0;
        }

        // Verify the attachment still exists (could have been manually deleted)
        $postExists = $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
              WHERE ID = %d AND post_type = 'attachment'
              LIMIT 1",
            (int) $id
        ));

        return $postExists ? (int) $id : 0;
    }

    /**
     * Normalize an image URL for dedup comparison.
     * Strips query strings (cache busters, tokens), lowercases scheme+host,
     * and ensures a consistent trailing state.
     */
    private static function normalizeImageUrl(string $url): string
    {
        $parsed = parse_url($url);
        if (!$parsed || !isset($parsed['host'])) {
            return $url;
        }

        // Rebuild without query string and fragment
        $normalized = strtolower($parsed['scheme'] ?? 'https') . '://'
            . strtolower($parsed['host'])
            . ($parsed['path'] ?? '/');

        return $normalized;
    }

    /**
     * Block private/reserved IP ranges and non-HTTP(S) schemes to prevent SSRF.
     */
    private static function isUrlAllowed(string $url): bool
    {
        $parsed = parse_url($url);

        if (!$parsed || !isset($parsed['scheme'], $parsed['host'])) {
            return false;
        }

        if (!in_array(strtolower($parsed['scheme']), ['http', 'https'], true)) {
            return false;
        }

        $host = $parsed['host'];

        if (in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true)) {
            return false;
        }

        $ip = gethostbyname($host);

        // gethostbyname returns the original string when resolution fails
        if ($ip === $host && !filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
}
