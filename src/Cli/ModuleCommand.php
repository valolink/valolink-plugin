<?php

declare(strict_types=1);

namespace Valolink\Plugin\Cli;

use Valolink\Plugin\ModuleManifest;
use Valolink\Plugin\Registry;
use Valolink\Plugin\Settings;

/**
 * The module switches of the Valolink settings page, from the command line.
 * Switching on or off only; a module's own settings stay on its page.
 */
final class ModuleCommand
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Registry $registry,
    ) {}

    /**
     * Lists the modules and whether each is on.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : table, csv, json or ids (the enabled ones, space-separated).
     * ---
     * default: table
     * ---
     *
     * ## EXAMPLES
     *
     *     wp valolink module list
     *
     * @subcommand list
     * @param string[]              $args
     * @param array<string, string> $assoc
     */
    public function list_(array $args, array $assoc): void
    {
        $rows = [];
        foreach ($this->registry->all() as $manifest) {
            $rows[] = [
                'id'      => $manifest->id,
                'enabled' => $this->settings->is_module_enabled($manifest->id) ? 'yes' : 'no',
                'module'  => $manifest->label(),
            ];
        }

        $format = $assoc['format'] ?? 'table';
        if ($format === 'ids') {
            \WP_CLI::line(implode(' ', array_column(array_filter($rows, static fn (array $r): bool => $r['enabled'] === 'yes'), 'id')));
            return;
        }
        \WP_CLI\Utils\format_items($format, $rows, ['id', 'enabled', 'module']);
    }

    /**
     * Switches modules on.
     *
     * ## OPTIONS
     *
     * <id>...
     * : Module ids, as `wp valolink module list` shows them.
     *
     * ## EXAMPLES
     *
     *     wp valolink module enable asset-version form_guard
     *
     * @param string[] $args
     */
    public function enable(array $args): void
    {
        foreach ($this->manifests($args) as $manifest) {
            if ($this->settings->is_module_enabled($manifest->id)) {
                \WP_CLI::log(sprintf('%s: already on.', $manifest->id));
                continue;
            }
            $this->settings->set_module_enabled($manifest->id, true);
            \WP_CLI::success(sprintf('%s switched on.', $manifest->id));
        }
    }

    /**
     * Switches modules off. Their settings are kept.
     *
     * ## OPTIONS
     *
     * <id>...
     * : Module ids, as `wp valolink module list` shows them.
     *
     * ## EXAMPLES
     *
     *     wp valolink module disable gb_convert
     *
     * @param string[] $args
     */
    public function disable(array $args): void
    {
        foreach ($this->manifests($args) as $manifest) {
            if (!$this->settings->is_module_enabled($manifest->id)) {
                \WP_CLI::log(sprintf('%s: already off.', $manifest->id));
                continue;
            }
            $this->settings->set_module_enabled($manifest->id, false);

            // As on the settings page: a module that leaves something outside the database cleans up.
            if (method_exists($manifest->class, 'on_disable')) {
                try {
                    ($manifest->class)::on_disable();
                } catch (\Throwable $e) {
                    \WP_CLI::warning(sprintf('%s did not clean up after itself: %s', $manifest->id, $e->getMessage()));
                }
            }
            \WP_CLI::success(sprintf('%s switched off.', $manifest->id));
        }
    }

    /**
     * Every id is checked before anything is switched, so a typo changes nothing.
     *
     * @param  string[] $ids
     * @return ModuleManifest[]
     */
    private function manifests(array $ids): array
    {
        $found = [];
        foreach ($ids as $id) {
            $manifest = $this->registry->get((string) $id);
            if ($manifest === null) {
                \WP_CLI::error(sprintf('No module "%s". See: wp valolink module list', $id));
            }
            $found[] = $manifest;
        }
        return $found;
    }
}
