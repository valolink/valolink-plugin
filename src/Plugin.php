<?php

declare(strict_types=1);

namespace Valolink\Plugin;

use Valolink\Plugin\Admin\SettingsPage;
use Valolink\Plugin\Modules\Accesslink\AccesslinkModule;
use Valolink\Plugin\Modules\AssetVersion\AssetVersionModule;
use Valolink\Plugin\Modules\Blocks\BlocksModule;
use Valolink\Plugin\Modules\Branding\BrandingModule;
use Valolink\Plugin\Modules\Comments\CommentsModule;
use Valolink\Plugin\Modules\Email\EmailModule;
use Valolink\Plugin\Modules\EngineLink\EngineLinkModule;
use Valolink\Plugin\Modules\FormGuard\FormGuardModule;
use Valolink\Plugin\Modules\GbConvert\GbConvertModule;
use Valolink\Plugin\Modules\Logging\LoggingModule;
use Valolink\Plugin\Modules\MaintenancePage\MaintenancePageModule;
use Valolink\Plugin\Modules\Scripts\ScriptsModule;
use Valolink\Plugin\Modules\Security\SecurityModule;
use Valolink\Plugin\Modules\Staging\MuPluginInstaller;
use Valolink\Plugin\Modules\Staging\StagingModule;
use Valolink\Plugin\Modules\Toolbox\ToolboxModule;
use Valolink\Plugin\Modules\Umami\UmamiModule;

final class Plugin
{
    public static function boot(): void
    {
        // Last-resort guard: boot() runs on `plugins_loaded`, so anything that
        // throws here would WSOD the site. Per-module failures are already
        // isolated in Loader::load(); this catches the surrounding wiring
        // (settings, registry, updater, settings page) so the plugin degrades
        // to inert-but-logged rather than fataling. Never let a Throwable escape.
        try {
            $settings = new Settings();
            $registry = new Registry();
            self::register_modules($registry, $settings);

            if (defined('VALOLINK_PLUGIN_GITHUB_REPO') && VALOLINK_PLUGIN_GITHUB_REPO !== 'OWNER/REPO') {
                (new Updater(VALOLINK_PLUGIN_FILE, VALOLINK_PLUGIN_GITHUB_REPO, VALOLINK_PLUGIN_VERSION))->register();
            }

            if (is_admin()) {
                (new SettingsPage($settings, $registry))->register();
                // Keep wp-content/mu-plugins/valolink-staging-loader.php in step with
                // the plugin's copy. on_activate installs it once; without this a
                // plugin update left the old loader in place indefinitely (an
                // MD5 compare, a copy only on mismatch).
                add_action('admin_init', static function (): void {
                    MuPluginInstaller::install();
                });
            }

            $loader = new Loader($settings, $registry, Context::detect());
            $loader->load();

            if (defined('WP_CLI') && WP_CLI) {
                \WP_CLI::add_command('valolink blocks', \Valolink\Plugin\Modules\Blocks\LocalStylesCommand::class);
                \WP_CLI::add_command('valolink library', \Valolink\Plugin\Modules\Library\LibraryCommand::class);
                \WP_CLI::add_command('valolink module', new \Valolink\Plugin\Cli\ModuleCommand($settings, $registry));
                \WP_CLI::add_command('valolink staging', new \Valolink\Plugin\Modules\Staging\StatusCommand($settings));
            }
        } catch (\Throwable $e) {
            error_log(sprintf(
                '[valolink-plugin] boot failed, plugin inactive this request: %s in %s:%d',
                $e->getMessage(),
                $e->getFile(),
                $e->getLine(),
            ));
        }
    }

    public static function on_activate(): void
    {
        if (get_option(Settings::OPTION_KEY) === false) {
            add_option(Settings::OPTION_KEY, ['modules' => []], '', false);
        }
        // Drop the staging mu-loader into wp-content/mu-plugins so that
        // "disable plugins on staging" can intercept active_plugins.
        MuPluginInstaller::install();
    }

    public static function on_deactivate(): void
    {
        // A file in wp-content outlives the plugin otherwise.
        MaintenancePageModule::on_disable();
        // The staging loader reads the settings by itself: left in place it
        // would keep switching plugins off on a copy with no settings page to
        // show why. Activation installs it again.
        MuPluginInstaller::remove();

        foreach (_get_cron_array() ?: [] as $timestamp => $hooks) {
            foreach (array_keys($hooks) as $hook) {
                if (is_string($hook) && str_starts_with($hook, 'valolink_')) {
                    wp_unschedule_hook($hook);
                }
            }
        }
    }

    public static function register_modules(Registry $registry, Settings $settings): void
    {
        $registry->register(new ModuleManifest(
            id: BrandingModule::MODULE_ID,
            label: static fn (): string => __('Agency Branding', 'valolink-plugin'),
            description: static fn (): string => __('Replace the WordPress login logo and add agency support contact info beneath the login form.', 'valolink-plugin'),
            class: BrandingModule::class,
        ));

        $registry->register(new ModuleManifest(
            id: StagingModule::MODULE_ID,
            label: static fn (): string => __('Staging', 'valolink-plugin'),
            description: static fn (): string => __('Detects staging environments (or forces staging mode) and lets you switch on per-feature controls: block indexing, intercept mail, disable Woo gateways, require login, redirect to a "coming soon" page, disable specific plugins, and block auto-updates. Configure under Valolink → Staging.', 'valolink-plugin'),
            class: StagingModule::class,
            default_enabled: false,
            constructor_args: [$settings],
        ));

        $registry->register(new ModuleManifest(
            id: EngineLinkModule::MODULE_ID,
            label: static fn (): string => __('EngineLink', 'valolink-plugin'),
            description: static fn (): string => __('Exposes REST endpoints for EngineLink to pull site inventory (WP version, PHP, plugins, health). Requires an API key set below.', 'valolink-plugin'),
            class: EngineLinkModule::class,
            default_enabled: false,
            constructor_args: [$settings],
        ));

        $registry->register(new ModuleManifest(
            id: BlocksModule::MODULE_ID,
            label: static fn (): string => __('Blocks', 'valolink-plugin'),
            description: static fn (): string => __('Block support shared by our sites. For now: GenerateBlocks Text blocks can be override slots in synced patterns, so each page fills in its own text.', 'valolink-plugin'),
            class: BlocksModule::class,
            default_enabled: false,
            constructor_args: [$settings],
        ));

        $registry->register(new ModuleManifest(
            id: AccesslinkModule::MODULE_ID,
            label: static fn (): string => __('Accesslink', 'valolink-plugin'),
            description: static fn (): string => __('Lets an authorised agent propose content changes over REST. Nothing is applied until a human approves it under Valolink → Accesslink. Needs its own API key and an explicit "accept new changes" toggle before it will take anything.', 'valolink-plugin'),
            class: AccesslinkModule::class,
            default_enabled: false,
            constructor_args: [$settings],
        ));

        $registry->register(new ModuleManifest(
            id: LoggingModule::MODULE_ID,
            label: static fn (): string => __('Event Log', 'valolink-plugin'),
            description: static fn (): string => __('Records site events (logins, plugin/theme changes, user changes, publishes) into a local table. Exposed to EngineLink via the same REST namespace. Pruned daily; retention configurable.', 'valolink-plugin'),
            class: LoggingModule::class,
            default_enabled: true,
            constructor_args: [$settings],
        ));

        $registry->register(new ModuleManifest(
            id: ScriptsModule::MODULE_ID,
            label: static fn (): string => __('Scripts', 'valolink-plugin'),
            description: static fn (): string => __('Manage JavaScript snippets and external script URLs with per-snippet loading strategy (head/async/defer/footer/on-interaction/on-scroll) and frontend/admin/logged-in/logged-out placement. Configure under Valolink → Scripts.', 'valolink-plugin'),
            class: ScriptsModule::class,
            default_enabled: false,
            constructor_args: [$settings],
        ));

        $registry->register(new ModuleManifest(
            id: UmamiModule::MODULE_ID,
            label: static fn (): string => __('Umami', 'valolink-plugin'),
            description: static fn (): string => __('Adds our Umami analytics tracker to the front end for the website ID set under Valolink → Umami. Editors and wp-admin are not tracked (logged-in shop customers are), and nothing is added on staging.', 'valolink-plugin'),
            class: UmamiModule::class,
            default_enabled: false,
            constructor_args: [$settings],
        ));

        $registry->register(new ModuleManifest(
            id: GbConvertModule::MODULE_ID,
            label: static fn (): string => __('GenerateBlocks v2 conversion', 'valolink-plugin'),
            description: static fn (): string => __('Converts GenerateBlocks v1 blocks (container, grid, headline, button, image, Pro accordion) to v2 blocks with GenerateBlocks\' own transforms: preview a post converted in the editor, or convert many in a row, each backed up first with a Restore button. wp-admin only; switch it off when the site is done. Under Valolink → GenerateBlocks v2.', 'valolink-plugin'),
            class: GbConvertModule::class,
            default_enabled: false,
            constructor_args: [$settings],
        ));

        $registry->register(new ModuleManifest(
            id: MaintenancePageModule::MODULE_ID,
            label: static fn (): string => __('Maintenance page', 'valolink-plugin'),
            description: static fn (): string => __('The customer\'s logo, colours and fonts on the page visitors see while WordPress updates, instead of the grey "Briefly unavailable for scheduled maintenance" box. Its own settings, optionally imported from Avada or GeneratePress. Configure under Valolink → Maintenance page.', 'valolink-plugin'),
            class: MaintenancePageModule::class,
            default_enabled: false,
            constructor_args: [$settings],
        ));

        $registry->register(new ModuleManifest(
            id: AssetVersionModule::MODULE_ID,
            label: static fn (): string => __('Asset Versioning', 'valolink-plugin'),
            description: static fn (): string => __('Stamps every local script and style URL with the file\'s modification time, front end and wp-admin. Our servers cache assets for ten years, which is only safe when the URL changes as the file does — and WordPress\'s default version does not change when a plugin updates, so visitors keep running the old file until they hard-refresh. Also hides the WordPress version from asset URLs without breaking cache busting. Configure under Valolink → Asset Versioning.', 'valolink-plugin'),
            class: AssetVersionModule::class,
            default_enabled: false,
            constructor_args: [$settings],
        ));

        $registry->register(new ModuleManifest(
            id: EmailModule::MODULE_ID,
            label: static fn (): string => __('Email (Resend)', 'valolink-plugin'),
            description: static fn (): string => __('Routes wp_mail() through Resend\'s HTTPS API — avoids blocked SMTP ports. Force From email/name, default Reply-To, BCC catch-all, fallback on failure, admin alerts, and a one-click test send. Per-message logging goes through the Event Log module. Configure under Valolink → Email.', 'valolink-plugin'),
            class: EmailModule::class,
            default_enabled: false,
            constructor_args: [$settings],
        ));

        $registry->register(new ModuleManifest(
            id: SecurityModule::MODULE_ID,
            label: static fn (): string => __('Security', 'valolink-plugin'),
            description: static fn (): string => __('Per-feature hardening toggles (disable XML-RPC, etc.). Configure under Valolink → Security.', 'valolink-plugin'),
            class: SecurityModule::class,
            default_enabled: false,
            constructor_args: [$settings],
        ));

        $registry->register(new ModuleManifest(
            id: FormGuardModule::MODULE_ID,
            label: static fn (): string => __('Form guard', 'valolink-plugin'),
            description: static fn (): string => __('Spam check for Contact Form 7, Avada Forms, WooCommerce sign-in, lost password, comments and reviews, and registration: a signed single-use token fetched by JavaScript plus an invisible decoy field. Replaces WP Armour and the standalone Valolink CF7 Guard; rejections go to the Event Log. Configure under Valolink → Form guard.', 'valolink-plugin'),
            class: FormGuardModule::class,
            default_enabled: false,
            constructor_args: [$settings],
        ));

        $registry->register(new ModuleManifest(
            id: CommentsModule::MODULE_ID,
            label: static fn (): string => __('Comments', 'valolink-plugin'),
            description: static fn (): string => __('Comment mode on the front end for editors and administrators: click a part of a page, write, send. Comments pin to what they were written on and can be read through Accesslink with the block they concern.', 'valolink-plugin'),
            class: CommentsModule::class,
            default_enabled: true,
        ));

        $registry->register(new ModuleManifest(
            id: ToolboxModule::MODULE_ID,
            label: static fn (): string => __('Toolbox', 'valolink-plugin'),
            description: static fn (): string => __('Grab-bag of small toggles (allow SVG uploads, …) that don\'t justify a module of their own. Configure under Valolink → Toolbox.', 'valolink-plugin'),
            class: ToolboxModule::class,
            default_enabled: false,
            constructor_args: [$settings],
        ));
    }
}
