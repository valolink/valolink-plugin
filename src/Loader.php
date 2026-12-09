<?php

declare(strict_types=1);

namespace Valolink\Plugin;

final class Loader
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Registry $registry,
        private readonly Context $context,
    ) {}

    /** @var array<string, Module> Enabled modules whose should_load() said no. */
    private array $skipped = [];

    public function load(): void
    {
        foreach ($this->registry->all() as $manifest) {
            if (!$this->settings->is_module_enabled($manifest->id)) {
                continue;
            }

            if (!class_exists($manifest->class)) {
                continue;
            }

            // Isolate each module. A module whose constructor, should_load(), or
            // register() throws must never take down the site or stop sibling
            // modules from loading — the plugin's Graceful Failure principle.
            // (This guards load-time only; a throw inside a hook callback fires
            // later and is outside any try/catch here — modules must still guard
            // their own runtime work.)
            try {
                /** @var Module $module */
                $module = new ($manifest->class)(...$manifest->constructor_args);

                if (!$module->should_load($this->context)) {
                    $this->skipped[$manifest->id] = $module;
                    continue;
                }

                $module->register();
            } catch (\Throwable $e) {
                self::log_failure($manifest->id, $e);
            }
        }

        // wp-login.php fires login_init however it was reached. When the
        // request did not look like the login screen at boot (a moved login
        // URL), the modules that sat out get a second look here, before any
        // login_* hook they would use.
        if (!$this->context->is_login && $this->skipped !== []) {
            add_action('login_init', [$this, 'load_for_login'], PHP_INT_MIN);
        }
    }

    public function load_for_login(): void
    {
        $context = $this->context->as_login();
        $skipped = $this->skipped;
        $this->skipped = [];

        foreach ($skipped as $id => $module) {
            try {
                if ($module->should_load($context)) {
                    $module->register();
                }
            } catch (\Throwable $e) {
                self::log_failure($id, $e);
            }
        }
    }

    private static function log_failure(string $id, \Throwable $e): void
    {
        error_log(sprintf(
            '[valolink-plugin] module "%s" failed to load and was skipped: %s in %s:%d',
            $id,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine(),
        ));
    }
}
