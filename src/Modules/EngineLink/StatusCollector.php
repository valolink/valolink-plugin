<?php

declare(strict_types=1);

namespace Valolink\Plugin\Modules\EngineLink;

final class StatusCollector
{
    public function collect(): array
    {
        return [
            'plugin_version' => VALOLINK_PLUGIN_VERSION,
            'collected_at'   => gmdate('Y-m-d\TH:i:s\Z'),
            'wordpress'      => $this->wordpress(),
            'php'            => $this->php(),
            'themes'         => $this->themes(),
            'plugins'        => $this->plugins(),
            'updates'        => $this->updates(),
            'users'          => $this->users(),
            'database'       => $this->database(),
            'health'         => $this->health(),
            'staging'        => $this->staging(),
            'umami'          => $this->umami(),
        ];
    }

    /**
     * Whether the Umami module is on and which Umami website it reports to
     * (null when none is set), so EngineLink can tell a site without the
     * tracker from one that has it. Never throws.
     *
     * @return array{module_enabled: bool|null, website_id: string|null}
     */
    private function umami(): array
    {
        try {
            $settings   = new \Valolink\Plugin\Settings();
            $website_id = (new \Valolink\Plugin\Modules\Umami\UmamiModule($settings))->website_id();

            return [
                'module_enabled' => $settings->is_module_enabled(\Valolink\Plugin\Modules\Umami\UmamiModule::MODULE_ID),
                'website_id'     => $website_id !== '' ? $website_id : null,
            ];
        } catch (\Throwable $e) {
            return ['module_enabled' => null, 'website_id' => null];
        }
    }

    /**
     * The Staging module's declaration and verdict, so EngineLink can list
     * undeclared production sites and unprotected clones. Never throws.
     *
     * @return array{module_enabled: bool|null, loader_version: string|null, declared: bool|null, production_host: string|null, home_host: string|null, active: bool|null, reason: string|null}
     */
    private function staging(): array
    {
        try {
            $settings = get_option('valolink_settings');
            $module   = is_array($settings) && is_array($settings['modules']['staging'] ?? null) ? $settings['modules']['staging'] : [];
            $enabled  = !empty($module['enabled']);
            $raw      = is_array($module['settings'] ?? null) ? $module['settings'] : [];
            $decision = \Valolink\Plugin\Modules\Staging\StagingDetector::decision($raw);

            $loader_version = null;
            if (defined('WPMU_PLUGIN_DIR')) {
                $loader = WPMU_PLUGIN_DIR . '/' . \Valolink\Plugin\Modules\Staging\MuPluginInstaller::FILENAME;
                if (is_file($loader) && preg_match('/^\s*\*\s*Version:\s*([0-9.]+)/m', (string) file_get_contents($loader, false, null, 0, 2048), $m)) {
                    $loader_version = $m[1];
                }
            }

            return [
                'module_enabled'  => $enabled,
                'loader_version'  => $loader_version,
                'declared'        => \Valolink\Plugin\Modules\Staging\StagingDetector::is_declared($raw),
                'production_host' => $decision['declared_host'] !== '' ? $decision['declared_host'] : null,
                'home_host'       => $decision['home_host'] !== '' ? $decision['home_host'] : null,
                'active'          => $enabled && $decision['staging'],
                'reason'          => $enabled ? $decision['reason'] : 'module_off',
            ];
        } catch (\Throwable) {
            return ['module_enabled' => null, 'loader_version' => null, 'declared' => null, 'production_host' => null, 'home_host' => null, 'active' => null, 'reason' => null];
        }
    }

    private function wordpress(): array
    {
        $tz = (string) get_option('timezone_string', '');
        if ($tz === '') {
            $offset = (float) get_option('gmt_offset', 0);
            $tz = 'UTC' . ($offset >= 0 ? '+' : '') . $offset;
        }

        return [
            'version'    => (string) get_bloginfo('version'),
            'language'   => (string) get_locale(),
            'timezone'   => $tz,
            'multisite'  => is_multisite(),
            'debug_mode' => defined('WP_DEBUG') && WP_DEBUG === true,
        ];
    }

    private function php(): array
    {
        $limit = ini_get('memory_limit');

        return [
            'version'            => PHP_VERSION,
            'memory_limit'       => $limit !== false ? $limit : null,
            'max_execution_time' => (int) ini_get('max_execution_time'),
        ] + PhpBuild::collect();
    }

    /** The active theme and, under a child theme, its parent: the parent carries the code and the updates. */
    private function themes(): array
    {
        $theme       = wp_get_theme();
        $update_data = get_site_transient('update_themes');
        $offers      = is_object($update_data) && is_array($update_data->response ?? null) ? $update_data->response : [];

        $describe = static function (\WP_Theme $theme) use ($offers): array {
            $update = $offers[$theme->get_stylesheet()] ?? null;
            return [
                'name'             => $theme->get('Name'),
                'slug'             => $theme->get_stylesheet(),
                'version'          => $theme->get('Version'),
                'author'           => wp_strip_all_tags((string) $theme->get('Author')),
                'update_available' => is_array($update),
                'new_version'      => is_array($update) ? ($update['new_version'] ?? null) : null,
            ];
        };

        $parent = $theme->parent();
        return ['active' => $describe($theme)] + ($parent instanceof \WP_Theme ? ['parent' => $describe($parent)] : []);
    }

    private function plugins(): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $all          = get_plugins();
        $active       = (array) get_option('active_plugins', []);
        $update_data  = get_site_transient('update_plugins');
        $with_updates = is_object($update_data) && isset($update_data->response)
            ? (array) $update_data->response
            : [];

        $result = [];
        foreach ($all as $file => $data) {
            $update = $with_updates[$file] ?? null;

            $result[] = [
                'name'             => $data['Name'],
                'slug'             => $file,
                'version'          => $data['Version'],
                'active'           => in_array($file, $active, true),
                'update_available' => $update !== null,
                'new_version'      => $update !== null ? ($update->new_version ?? null) : null,
                'author'           => wp_strip_all_tags($data['Author']),
            ];
        }

        usort($result, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $result;
    }

    private function updates(): array
    {
        $core_data    = get_site_transient('update_core');
        $wp_update    = false;
        $wp_new       = null;

        if (is_object($core_data) && !empty($core_data->updates)) {
            foreach ($core_data->updates as $update) {
                if (isset($update->response) && $update->response === 'upgrade') {
                    $wp_update = true;
                    $wp_new    = $update->version ?? null;
                    break;
                }
            }
        }

        $plugin_data  = get_site_transient('update_plugins');
        $plugin_count = is_object($plugin_data) && isset($plugin_data->response)
            ? count((array) $plugin_data->response)
            : 0;

        $theme_data  = get_site_transient('update_themes');
        $theme_count = is_object($theme_data) && isset($theme_data->response)
            ? count((array) $theme_data->response)
            : 0;

        // The newest release of the running branch, which /update installs
        // unless it is told `major`.
        $minor = SiteUpdate::core_offer(false);

        return [
            'wordpress_update_available' => $wp_update,
            'new_wordpress_version'      => $wp_new,
            'minor_wordpress_version'    => $minor ? (string) ($minor->version ?? $minor->current) : null,
            'plugin_updates_count'       => $plugin_count,
            'theme_updates_count'        => $theme_count,
        ];
    }

    private function users(): array
    {
        $counts = count_users();

        return [
            'admin_count' => $counts['avail_roles']['administrator'] ?? 0,
            'total_count' => $counts['total_users'],
        ];
    }

    private function database(): array
    {
        global $wpdb;

        $size = $wpdb->get_var(
            'SELECT ROUND(SUM(data_length + index_length) / 1048576, 2) FROM information_schema.TABLES WHERE table_schema = DATABASE()',
        );

        return [
            'size_mb' => $size !== null ? (float) $size : null,
        ] + $this->autoload();
    }

    /**
     * The options WordPress loads on every request: their total size and the
     * five largest, an early sign of a slow site. Counted from the set this
     * request already holds, so it costs no query. Never throws.
     *
     * @return array{autoload_kb: float|null, autoload_top: list<array{name: string, kb: float}>}
     */
    private function autoload(): array
    {
        try {
            $sizes = [];
            foreach (wp_load_alloptions() as $name => $value) {
                $sizes[(string) $name] = strlen(is_scalar($value) ? (string) $value : (string) maybe_serialize($value));
            }
            arsort($sizes);

            $top = [];
            foreach (array_slice($sizes, 0, 5, true) as $name => $bytes) {
                $top[] = ['name' => $name, 'kb' => round($bytes / 1024, 1)];
            }

            return ['autoload_kb' => round(array_sum($sizes) / 1024, 1), 'autoload_top' => $top];
        } catch (\Throwable) {
            return ['autoload_kb' => null, 'autoload_top' => []];
        }
    }

    private function health(): array
    {
        // Check for cron events that have been overdue for more than 2 hours.
        $cron    = _get_cron_array() ?: [];
        $now     = time();
        $cron_ok = true;
        foreach ($cron as $timestamp => $hooks) {
            if (is_int($timestamp) && $timestamp < ($now - 2 * HOUR_IN_SECONDS)) {
                $cron_ok = false;
                break;
            }
        }

        return [
            'loopback_ok'         => null, // requires an outbound HTTP request; deferred to EngineLink
            'scheduled_events_ok' => $cron_ok,
            'https_ok'            => str_starts_with((string) get_option('home', ''), 'https://'),
            // "Discourage search engines" left on after launch hides a live site.
            'search_engines_allowed' => (string) get_option('blog_public', '1') !== '0',
        ];
    }
}
