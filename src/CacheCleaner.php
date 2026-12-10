<?php

declare(strict_types=1);

namespace Valolink\Plugin;

/**
 * Purges page caches after a change that is not a post save.
 *
 * Post edits look after themselves: caching plugins hook `save_post` and clear
 * exactly the pages affected, which was confirmed by probe — an approved
 * `update_text` was visible to an anonymous visitor on a warmed cache with no
 * purge at all.
 *
 * Menus are the exception, and the reason this exists. A menu is not a post, so
 * nothing fires, and the change is real but invisible until something else
 * happens to clear the cache — the worst kind of bug to chase, because the
 * database is right and the page is wrong.
 *
 * Every call is guarded: this runs on client sites with whatever caching stack
 * they happen to have, and a missing plugin must be a no-op rather than a fatal.
 */
final class CacheCleaner
{
    /**
     * Clear whole-site page caches. True when a cache plugin was found and told to.
     *
     * Whole-site rather than per-URL on purpose: the changes that need this
     * appear on every page, so there is no smaller correct answer. One cache
     * failing to clear never stops the next, nor the caller.
     */
    public static function purge_site(): bool
    {
        $purged = false;
        $steps  = [
            // WP Rocket — the agency default.
            static fn (): bool => function_exists('rocket_clean_domain') && (rocket_clean_domain() || true),
            // LiteSpeed Cache.
            static function (): bool {
                if (!has_action('litespeed_purge_all')) {
                    return false;
                }
                do_action('litespeed_purge_all');
                return true;
            },
            // W3 Total Cache.
            static fn (): bool => function_exists('w3tc_flush_all') && (w3tc_flush_all() || true),
            // WP Super Cache.
            static fn (): bool => function_exists('wp_cache_clear_cache') && (wp_cache_clear_cache() || true),
            // Cache Enabler, and anything else following the convention. The
            // name is from when only Accesslink purged; sites hook it.
            static function (): bool {
                do_action('valolink_accesslink_purged_cache');
                return false;
            },
        ];

        foreach ($steps as $step) {
            try {
                $purged = $step() || $purged;
            } catch (\Throwable $e) {
                error_log('[valolink-plugin] page cache not cleared: ' . $e->getMessage());
            }
        }

        return $purged;
    }
}
