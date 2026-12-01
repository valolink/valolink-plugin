<?php

declare(strict_types=1);

namespace Valolink\Plugin;

/**
 * A module whose settings EngineLink may read and change over
 * `enginelink/v1/modules/<id>` (EngineLinkModule::REMOTE_MODULES). Opt-in per
 * module: the EngineLink key reaches only the modules listed there, and only
 * through the module's own validation.
 */
interface RemoteSettings
{
    /**
     * The settings as EngineLink reads them, in the shape apply_remote_settings() takes.
     *
     * @return array<string, mixed>
     */
    public function remote_settings(): array;

    /**
     * Validates and saves the given settings; a key left out stays as it is.
     * Nothing is saved when anything in the input is refused.
     *
     * @param array<string, mixed> $input
     */
    public function apply_remote_settings(array $input): true|\WP_Error;
}
