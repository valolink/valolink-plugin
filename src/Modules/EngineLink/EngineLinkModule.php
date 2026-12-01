<?php

declare(strict_types=1);

namespace Valolink\Plugin\Modules\EngineLink;

use Valolink\Plugin\Admin\SettingsPage;
use Valolink\Plugin\Context;
use Valolink\Plugin\Module;
use Valolink\Plugin\Modules\Umami\UmamiModule;
use Valolink\Plugin\RemoteSettings;
use Valolink\Plugin\Settings;

final class EngineLinkModule implements Module
{
    public const MODULE_ID        = 'enginelink';
    public const SUBPAGE_SLUG     = 'valolink-enginelink';
    public const REGEN_KEY_ACTION = 'valolink_regen_enginelink_key';
    public const REGEN_KEY_NONCE  = 'valolink_regen_enginelink_key';
    public const REST_NAMESPACE   = 'enginelink/v1';

    /**
     * The modules EngineLink may switch on or off and set up over
     * /modules/<id>: module id => a RemoteSettings class. Listed one by one,
     * so the key cannot reach Security, Staging or its own module.
     */
    private const REMOTE_MODULES = [
        UmamiModule::MODULE_ID => UmamiModule::class,
    ];

    public function __construct(private readonly Settings $settings) {}

    public function should_load(Context $context): bool
    {
        // Every request since 2026-10-29: the PHP error collector (EngineLink's
        // after-update watch) has to see the front end, where visitors meet
        // the errors. The admin and REST hooks only fire in their contexts.
        return true;
    }

    public function register(): void
    {
        (new ErrorCollector())->register();
        add_action('admin_menu', [$this, 'add_settings_page']);
        add_action('admin_post_' . self::REGEN_KEY_ACTION, [$this, 'handle_regen_key']);
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function uninstall(): void
    {
        ErrorCollector::drop();
        $this->settings->forget_module(self::MODULE_ID);
    }

    // -------------------------------------------------------------------------
    // Settings page
    // -------------------------------------------------------------------------

    public function add_settings_page(): void
    {
        add_submenu_page(
            SettingsPage::MENU_SLUG,
            __('EngineLink', 'valolink-plugin'),
            __('EngineLink', 'valolink-plugin'),
            'manage_options',
            self::SUBPAGE_SLUG,
            [$this, 'render_settings_page'],
        );
    }

    public function render_settings_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $api_key = $this->ensure_api_key();
        $updated = isset($_GET['updated']) && $_GET['updated'] === '1';
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('EngineLink', 'valolink-plugin'); ?></h1>

            <?php if ($updated) : ?>
                <div class="notice notice-success is-dismissible"><p>
                    <?php esc_html_e('API key regenerated.', 'valolink-plugin'); ?>
                </p></div>
            <?php endif; ?>

            <p><?php esc_html_e('EngineLink pulls site status data from this WordPress install on demand. Copy the API key below and paste it into the EngineLink site settings.', 'valolink-plugin'); ?></p>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Base URL', 'valolink-plugin'); ?></th>
                    <td><code><?php echo esc_html(rest_url(self::REST_NAMESPACE)); ?></code></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('API Key', 'valolink-plugin'); ?></th>
                    <td>
                        <div style="display:flex;gap:8px;align-items:center;max-width:520px;">
                            <input
                                id="valolink-enginelink-key"
                                type="text"
                                class="regular-text code"
                                value="<?php echo esc_attr($api_key); ?>"
                                readonly
                                style="flex:1;"
                            >
                            <button
                                type="button"
                                class="button"
                                onclick="(function(btn){
                                    navigator.clipboard.writeText(document.getElementById('valolink-enginelink-key').value).then(function(){
                                        var orig = btn.textContent;
                                        btn.textContent = '<?php echo esc_js(__('Copied!', 'valolink-plugin')); ?>';
                                        setTimeout(function(){ btn.textContent = orig; }, 2000);
                                    });
                                })(this)"
                            ><?php esc_html_e('Copy', 'valolink-plugin'); ?></button>
                        </div>
                    </td>
                </tr>
            </table>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:16px;">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::REGEN_KEY_ACTION); ?>">
                <?php wp_nonce_field(self::REGEN_KEY_NONCE); ?>
                <?php submit_button(__('Regenerate API key', 'valolink-plugin'), 'secondary', 'submit', false); ?>
                <p class="description" style="margin-top:8px;"><?php esc_html_e('Regenerating invalidates the current key immediately. Update EngineLink before regenerating.', 'valolink-plugin'); ?></p>
            </form>
        </div>
        <?php
    }

    public function handle_regen_key(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Insufficient permissions.', 'valolink-plugin'), '', ['response' => 403]);
        }

        check_admin_referer(self::REGEN_KEY_NONCE);

        $this->settings->set_module_settings(self::MODULE_ID, ['api_key' => bin2hex(random_bytes(24))]);

        wp_safe_redirect(add_query_arg(
            ['page' => self::SUBPAGE_SLUG, 'updated' => '1'],
            admin_url('admin.php'),
        ));
        exit;
    }

    // -------------------------------------------------------------------------
    // REST API
    // -------------------------------------------------------------------------

    public function register_routes(): void
    {
        $auth = new EnginelinkAuth($this->settings);

        register_rest_route(self::REST_NAMESPACE, '/ping', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [$this, 'handle_ping'],
            'permission_callback' => [$auth, 'check'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/status', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [$this, 'handle_status'],
            'permission_callback' => [$auth, 'check'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/self-update', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'handle_self_update'],
            'permission_callback' => [$auth, 'check'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/update', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'handle_update'],
            'permission_callback' => [$auth, 'check'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/pages', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [$this, 'handle_pages'],
            'permission_callback' => [$auth, 'check'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/php-errors', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [$this, 'handle_php_errors'],
            'permission_callback' => [$auth, 'check'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/order-counts', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [$this, 'handle_order_counts'],
            'permission_callback' => [$auth, 'check'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/modules/(?P<module>[a-z0-9_]+)', [
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [$this, 'handle_module_get'],
                'permission_callback' => [$auth, 'check'],
            ],
            [
                'methods'             => \WP_REST_Server::EDITABLE,
                'callback'            => [$this, 'handle_module_put'],
                'permission_callback' => [$auth, 'check'],
            ],
        ]);
    }

    public function handle_module_get(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $id     = (string) $request->get_param('module');
        $module = $this->remote_module($id);

        return is_wp_error($module) ? $module : new \WP_REST_Response($this->module_state($id, $module));
    }

    /** JSON body: enabled (bool) and/or settings (object); what is left out stays as it is. */
    public function handle_module_put(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $id     = (string) $request->get_param('module');
        $module = $this->remote_module($id);
        if (is_wp_error($module)) {
            return $module;
        }

        $body     = $request->get_json_params();
        $body     = is_array($body) ? $body : [];
        $settings = $body['settings'] ?? [];
        if (!is_array($settings) || array_diff(array_keys($body), ['enabled', 'settings']) !== []) {
            return new \WP_Error('invalid_body', 'The body is {"enabled": bool, "settings": {…}}, either or both.', ['status' => 400]);
        }

        // Settings first: a refused value changes nothing, the switch included.
        $before  = $this->module_state($id, $module);
        $applied = $module->apply_remote_settings($settings);
        if (is_wp_error($applied)) {
            return $applied;
        }
        if (array_key_exists('enabled', $body)) {
            $enabled = filter_var($body['enabled'], FILTER_VALIDATE_BOOLEAN);
            $this->settings->set_module_enabled($id, $enabled);
            // As on the settings page: a module that leaves something outside the database cleans up.
            if ($before['enabled'] && !$enabled && method_exists($module, 'on_disable')) {
                try {
                    $module::on_disable();
                } catch (\Throwable $e) {
                    error_log(sprintf('[valolink-plugin] module "%s" failed to clean up on disable: %s', $id, $e->getMessage()));
                }
            }
        }

        $after = $this->module_state($id, $module);
        // Cached pages were built with the old settings, and nobody is in wp-admin to clear them.
        $after['cache_purged'] = $after !== $before && self::purge_page_cache();

        return new \WP_REST_Response($after);
    }

    private function remote_module(string $id): RemoteSettings|\WP_Error
    {
        $class = self::REMOTE_MODULES[$id] ?? null;
        if ($class === null) {
            return new \WP_Error('valolink_no_such_module', sprintf('No module "%s" can be set from EngineLink.', $id), ['status' => 404]);
        }

        // Built here, not taken from the loader: a module that is off was never loaded.
        return new $class($this->settings);
    }

    /** @return array{module: string, enabled: bool, settings: array<string, mixed>} */
    private function module_state(string $id, RemoteSettings $module): array
    {
        return [
            'module'   => $id,
            'enabled'  => $this->settings->is_module_enabled($id),
            'settings' => $module->remote_settings(),
        ];
    }

    private static function purge_page_cache(): bool
    {
        try {
            if (function_exists('rocket_clean_domain')) {
                rocket_clean_domain();
                return true;
            }
        } catch (\Throwable $e) {
            error_log('[valolink-plugin] enginelink: page cache not cleared: ' . $e->getMessage());
        }

        return false;
    }

    /** ?since=<ISO 8601 or unix>, default 24 h back, at most 14 days. */
    public function handle_php_errors(\WP_REST_Request $request): \WP_REST_Response
    {
        $since = self::since_param($request, DAY_IN_SECONDS, ErrorCollector::KEEP_DAYS * DAY_IN_SECONDS);
        return new \WP_REST_Response(ErrorCollector::report($since));
    }

    /** ?since=<ISO 8601 or unix>, default 7 days back, at most 60 days. */
    public function handle_order_counts(\WP_REST_Request $request): \WP_REST_Response
    {
        $since = self::since_param($request, 7 * DAY_IN_SECONDS, 60 * DAY_IN_SECONDS);
        return new \WP_REST_Response(OrderCounts::report($since));
    }

    private static function since_param(\WP_REST_Request $request, int $default, int $max): int
    {
        $raw   = $request->get_param('since');
        $since = is_numeric($raw) ? (int) $raw : (is_string($raw) && $raw !== '' ? (int) strtotime($raw) : 0);
        if ($since <= 0) {
            $since = time() - $default;
        }
        return max($since, time() - $max);
    }

    public function handle_ping(): \WP_REST_Response
    {
        return new \WP_REST_Response([
            'ok'             => true,
            'plugin_version' => VALOLINK_PLUGIN_VERSION,
        ]);
    }

    public function handle_status(): \WP_REST_Response
    {
        return new \WP_REST_Response((new StatusCollector())->collect());
    }

    public function handle_self_update(): \WP_REST_Response|\WP_Error
    {
        $result = SelfUpdate::run();

        return is_wp_error($result) ? $result : new \WP_REST_Response($result);
    }

    /** Body or query: type = plugin | theme | core, slug (not for core), major (core only). */
    public function handle_update(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $result = SiteUpdate::run(
            (string) $request->get_param('type'),
            (string) $request->get_param('slug'),
            filter_var($request->get_param('major'), FILTER_VALIDATE_BOOLEAN),
        );

        return is_wp_error($result) ? $result : new \WP_REST_Response($result);
    }

    public function handle_pages(\WP_REST_Request $request): \WP_REST_Response
    {
        // ?types=page,post,product — which public post types to list; pages when left out.
        $raw   = $request->get_param('types');
        $types = is_string($raw) && $raw !== '' ? array_map('sanitize_key', explode(',', $raw)) : ['page'];

        return new \WP_REST_Response((new PageLister())->collect($types));
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function ensure_api_key(): string
    {
        $key = $this->setting('api_key', '');
        if (is_string($key) && $key !== '') {
            return $key;
        }

        $key = bin2hex(random_bytes(24));
        $this->settings->set_module_settings(self::MODULE_ID, ['api_key' => $key]);

        return $key;
    }

    private function setting(string $key, mixed $default = null): mixed
    {
        return $this->settings->get_module_setting(self::MODULE_ID, $key, $default);
    }
}
