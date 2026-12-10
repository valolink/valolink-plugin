<?php

declare(strict_types=1);

namespace Valolink\Plugin\Modules\Staging;

use Valolink\Plugin\Settings;

/**
 * What the Staging module makes of this site, for scripts and for a look over
 * SSH. Read-only: the production host is declared on the settings page, where
 * a host that looks like a copy is questioned first.
 */
final class StatusCommand
{
    public function __construct(private readonly Settings $settings) {}

    /**
     * Shows whether this site counts as a staging copy and why.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : table or json.
     * ---
     * default: table
     * ---
     *
     * [--exit-code]
     * : Exit 0 when staging mode is active here, 1 when not.
     *
     * ## EXAMPLES
     *
     *     wp valolink staging status
     *     wp valolink staging status --exit-code && echo "a copy"
     *
     * @param string[]              $args
     * @param array<string, string> $assoc
     */
    public function status(array $args, array $assoc): void
    {
        $raw      = $this->settings->all()['modules'][StagingModule::MODULE_ID]['settings'] ?? [];
        $raw      = is_array($raw) ? $raw : [];
        $enabled  = $this->settings->is_module_enabled(StagingModule::MODULE_ID);
        $decision = StagingDetector::decision($raw);
        $active   = $enabled && $decision['staging'];

        $status = [
            'module_enabled'  => $enabled,
            'active'          => $active,
            'reason'          => $enabled ? $decision['reason'] : 'module_off',
            'home_host'       => $decision['home_host'],
            'production_host' => $decision['declared_host'],
            'loader'          => MuPluginInstaller::is_installed(),
        ];

        if (($assoc['format'] ?? 'table') === 'json') {
            \WP_CLI::line((string) wp_json_encode($status));
        } else {
            $rows = [];
            foreach ($status as $field => $value) {
                $rows[] = ['field' => $field, 'value' => is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value];
            }
            \WP_CLI\Utils\format_items('table', $rows, ['field', 'value']);
        }

        if (isset($assoc['exit-code'])) {
            \WP_CLI::halt($active ? 0 : 1);
        }
    }
}
