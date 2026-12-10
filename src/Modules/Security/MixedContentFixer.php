<?php

declare(strict_types=1);

namespace Valolink\Plugin\Modules\Security;

/**
 * Rewrites http:// to https:// in a front-end page on its way out, for a site
 * whose database (or a theme, or a plugin) still prints insecure URLs. What
 * Really Simple Security's mixed content fixer does, so that plugin can go.
 *
 * A plaster, not the cure: the cure is a search-replace of the old http:// URLs
 * in the database. Every fixed page says how many URLs it had to rewrite in an
 * `X-Valolink-Mixed-Content: fixed=N` response header — when the pages answer
 * fixed=0, switch the toggle off.
 *
 * What is rewritten:
 *   - every URL of the site's own host (with and without www), also JSON-escaped
 *     (http:\/\/), wherever it stands in the page;
 *   - for any host, the places a browser loads a resource from or posts to:
 *     src, srcset (also the lazy-load and preload forms), poster, <object data>,
 *     form action, stylesheet/preload/icon <link href>, CSS url() and @import.
 * Plain links to other sites and xmlns="http://www.w3.org/…" are left alone.
 *
 * The buffer opens at template_redirect, so it sits inside a page cache's own
 * buffer (WP Rocket opens its in advanced-cache.php) and the cache stores the
 * fixed page. Admin, REST, AJAX, cron and feeds never get here.
 *
 * GRACEFUL FAILURE: the callback returns the page untouched on any error or
 * failed regex. A broken fixer leaves mixed content; it never blanks a page.
 */
final class MixedContentFixer
{
    public const HEADER = 'X-Valolink-Mixed-Content';

    private const RESOURCE_ATTRIBUTES = 'src|data-src|data-lazy-src|poster|data|action';
    private const LINK_RELS           = 'stylesheet|preload|modulepreload|icon|manifest';

    public function register(): void
    {
        add_action('template_redirect', [$this, 'start_buffer'], 0);
    }

    public function start_buffer(): void
    {
        if (!is_ssl() || is_feed() || is_robots()) {
            return;
        }
        ob_start([$this, 'filter_buffer']);
    }

    public function filter_buffer(string $buffer): string
    {
        try {
            // Only whole HTML documents: a JSON or file response from a
            // template_redirect handler passes through as it is.
            if (stripos($buffer, '<html') === false) {
                return $buffer;
            }
            $count = 0;
            $fixed = self::fix($buffer, $this->own_hosts(), $count);
            if (!headers_sent()) {
                header(self::HEADER . ': fixed=' . $count);
            }
            return $fixed;
        } catch (\Throwable $e) {
            error_log('[valolink-plugin] mixed content fixer failed (page left as is): ' . $e->getMessage());
            return $buffer;
        }
    }

    /**
     * @param array<int, string> $own_hosts hosts whose every http:// URL is rewritten
     * @param int                $count     set to the number of URLs rewritten
     */
    public static function fix(string $html, array $own_hosts, ?int &$count = 0): string
    {
        $count = 0;
        if (stripos($html, 'http:') === false) {
            return $html;
        }

        $steps = [];

        if ($own_hosts !== []) {
            $hosts = implode('|', array_map(static fn(string $h): string => preg_quote($h, '#'), $own_hosts));
            // The lookahead keeps example.fi from matching example.fi.other.com.
            $steps[] = [
                '#http:(//|\\\\/\\\\/)(' . $hosts . ')(?![a-z0-9-]|\.[a-z0-9])#i',
                static fn(array $m): string => 'https:' . $m[1] . $m[2],
            ];
        }

        $steps[] = [
            '#(\s(?:' . self::RESOURCE_ATTRIBUTES . ')\s*=\s*["\']?)http://#i',
            static fn(array $m): string => $m[1] . 'https://',
        ];
        $steps[] = [
            '#url\(\s*(["\']?)http://#i',
            static fn(array $m): string => 'url(' . $m[1] . 'https://',
        ];
        // @import "…" without url(); a blocked one takes its whole stylesheet with it.
        $steps[] = [
            '#(@import\s+["\'])http://#i',
            static fn(array $m): string => $m[1] . 'https://',
        ];

        foreach ($steps as [$pattern, $callback]) {
            $html = self::replace($pattern, $callback, $html, $count);
        }

        // srcset holds several URLs in one value; so do the lazy-load copies
        // and a preload link's imagesrcset.
        $html = self::replace(
            '#(\s(?:data-lazy-|data-|image)?srcset\s*=\s*)(["\'])(.*?)\2#is',
            static function (array $m) use (&$count): string {
                $value = str_ireplace('http://', 'https://', $m[3], $n);
                $count += $n;
                return $m[1] . $m[2] . $value . $m[2];
            },
            $html,
        );

        // <link href> only where the browser fetches it; rel="profile" and
        // canonical links to another site are not resources.
        $html = self::replace(
            '#<link\b[^>]*>#i',
            static function (array $m) use (&$count): string {
                if (!preg_match('#\srel\s*=\s*["\']?[^"\'>]*\b(?:' . self::LINK_RELS . ')\b#i', $m[0])) {
                    return $m[0];
                }
                $tag = preg_replace('#(\shref\s*=\s*["\']?)http://#i', '$1https://', $m[0], -1, $n);
                if ($tag === null) {
                    return $m[0];
                }
                $count += $n;
                return $tag;
            },
            $html,
        );

        return $html;
    }

    /** preg_replace_callback that keeps the input when the regex engine gives up. */
    private static function replace(string $pattern, callable $callback, string $html, ?int &$count = null): string
    {
        $result = preg_replace_callback($pattern, $callback, $html, -1, $n);
        if ($result === null) {
            return $html;
        }
        if ($count !== null) {
            $count += $n;
        }
        return $result;
    }

    /**
     * The home and site URL hosts, each with and without www.
     *
     * @return array<int, string>
     */
    private function own_hosts(): array
    {
        $hosts = [];
        foreach ([home_url(), site_url()] as $url) {
            $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
            if ($host === '') {
                continue;
            }
            $bare    = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
            $hosts[] = $bare;
            $hosts[] = 'www.' . $bare;
        }
        return array_values(array_unique($hosts));
    }
}
