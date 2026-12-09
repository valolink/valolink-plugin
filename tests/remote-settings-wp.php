<?php
/**
 * EngineLink's module routes (GET/PUT enginelink/v1/modules/<id>) against a
 * real WordPress, through the REST server:
 *   WP_LOAD=/path/to/wp-load.php php tests/remote-settings-wp.php
 *
 * WRITES valolink_settings while it runs and puts the option back as it was
 * at the end (a scratch site all the same: ~/valolink/localwp). Checks the
 * key, the list of modules the key reaches, that a refused value changes
 * nothing, that what is left out stays, and that /status reports the result.
 */
declare(strict_types=1);

$load = getenv('WP_LOAD');
if (!$load || !is_file($load)) {
    fwrite(STDERR, "Set WP_LOAD to a WordPress wp-load.php\n");
    exit(2);
}
$_SERVER['HTTP_HOST'] ??= 'localhost';
require $load;
if (!class_exists(\Valolink\Plugin\Settings::class)) {
    require dirname(__DIR__) . '/src/Autoloader.php';
    \Valolink\Plugin\Autoloader::register();
}
if (!defined('VALOLINK_PLUGIN_VERSION')) {
    define('VALOLINK_PLUGIN_VERSION', 'test');
}
use Valolink\Plugin\Modules\EngineLink\EngineLinkModule;
use Valolink\Plugin\Modules\EngineLink\StatusCollector;
use Valolink\Plugin\Modules\Umami\UmamiModule;
use Valolink\Plugin\Settings;

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "\n     " . $detail) . "\n";
    if (!$ok) {
        $failures++;
    }
}

const KEY = 'remote-settings-test-key';
const ID  = 'ab226a42-4040-4181-8b89-f256b4ea0d2a';

$original = get_option(Settings::OPTION_KEY, null);
update_option(Settings::OPTION_KEY, ['modules' => ['enginelink' => ['enabled' => true, 'settings' => ['api_key' => KEY]]]], false);

// One Settings for the whole run, as within one request on a site.
$settings = new Settings();
$module   = new EngineLinkModule($settings);
add_action('rest_api_init', [$module, 'register_routes']);
$server = rest_get_server();

function call(string $method, string $module, ?array $body = null, string $key = KEY): array
{
    $request = new WP_REST_Request($method, '/enginelink/v1/modules/' . $module);
    if ($key !== '') {
        $request->set_header('authorization', 'Bearer ' . $key);
    }
    if ($body !== null) {
        $request->set_header('content-type', 'application/json');
        $request->set_body(wp_json_encode($body));
    }
    $response = rest_do_request($request);

    return [$response->get_status(), $response->get_data()];
}
function saved(): array
{
    $all = get_option(Settings::OPTION_KEY);
    return is_array($all['modules']['umami'] ?? null) ? $all['modules']['umami'] : [];
}

try {
    [$status] = call('GET', 'umami', null, '');
    check('no key is a 401', $status === 401, (string) $status);
    [$status] = call('PUT', 'umami', ['enabled' => true], 'wrong');
    check('a wrong key is a 401', $status === 401, (string) $status);
    check('and switched nothing on', saved() === []);

    foreach (['security', 'staging', 'enginelink', 'nosuch'] as $other) {
        [$status, $data] = call('PUT', $other, ['enabled' => false]);
        check("$other is not reachable (404)", $status === 404 && ($data['code'] ?? '') === 'valolink_no_such_module', $status . ' ' . wp_json_encode($data));
    }
    check('the EngineLink module is still on, its key in place', $settings->is_module_enabled('enginelink') && $settings->get_module_setting('enginelink', 'api_key') === KEY);

    [$status, $data] = call('GET', 'umami');
    check('a fresh site: off, no website ID, the defaults', $status === 200 && $data['enabled'] === false && $data['settings']['website_id'] === ''
        && $data['settings']['consent'] === 'none' && $data['settings']['ev_contact'] === true && $data['settings']['ev_search'] === false
        && in_array('pdf', $data['settings']['download_extensions'], true) && $data['settings']['rules'] === [], wp_json_encode($data));

    [$status, $data] = call('PUT', 'umami', ['enabled' => true, 'settings' => ['website_id' => strtoupper(ID)]]);
    check('switched on with a website ID', $status === 200 && $data['enabled'] === true && $data['settings']['website_id'] === ID, wp_json_encode($data));
    check('cache_purged is false without WP Rocket', $data['cache_purged'] === function_exists('rocket_clean_domain'));
    check('and it is in the database', !empty(saved()['enabled']) && saved()['settings']['website_id'] === ID);
    check('a module built from the saved settings prints for that ID', (new UmamiModule(new Settings()))->website_id() === ID);

    $status_umami = (new StatusCollector())->collect()['umami'];
    check('/status reports it', $status_umami === ['module_enabled' => true, 'website_id' => ID], wp_json_encode($status_umami));

    [$status, $data] = call('PUT', 'umami', ['enabled' => false, 'settings' => ['website_id' => 'not-an-id']]);
    check('a bad website ID is a 400', $status === 400 && $data['code'] === 'invalid_website_id', $status . ' ' . wp_json_encode($data));
    check('and nothing changed, the switch included', !empty(saved()['enabled']) && saved()['settings']['website_id'] === ID);

    [$status, $data] = call('PUT', 'umami', ['settings' => ['api_key' => 'x']]);
    check('an unknown setting is a 400', $status === 400 && $data['code'] === 'unknown_setting', $status . ' ' . wp_json_encode($data));
    [$status, $data] = call('PUT', 'umami', ['settings' => ['consent' => 'maybe']]);
    check('an unknown consent mode is a 400', $status === 400 && $data['code'] === 'invalid_consent', $status . ' ' . wp_json_encode($data));
    [$status, $data] = call('PUT', 'umami', ['website_id' => ID]);
    check('a setting outside "settings" is a 400', $status === 400 && $data['code'] === 'invalid_body', $status . ' ' . wp_json_encode($data));
    [$status, $data] = call('PUT', 'umami', ['settings' => ['test_mode' => true, 'rules' => [['selector' => '.cta', 'event' => 'Bad Name']]]]);
    check('a rule that cannot be used is a 400', $status === 400 && $data['code'] === 'invalid_rules', $status . ' ' . wp_json_encode($data));
    check('and the rest of that request was not saved', empty(saved()['settings']['test_mode']));

    [$status, $data] = call('PUT', 'umami', ['settings' => [
        'consent'             => 'auto',
        'delay_load'          => true,
        'ev_search'           => true,
        'ev_outbound'         => false,
        'download_extensions' => ['PDF', '.zip', 'b@d'],
        'rules'               => [['selector' => 'a.cta | .x', 'event' => 'cta_click']],
    ]]);
    $s = $data['settings'] ?? [];
    check('settings saved, the rest left alone', $status === 200 && $s['consent'] === 'auto' && $s['delay_load'] === true && $s['ev_search'] === true && $s['ev_outbound'] === false
        && $s['website_id'] === ID && $data['enabled'] === true && $s['ev_contact'] === true, wp_json_encode($data));
    check('extensions cleaned as on the settings page', $s['download_extensions'] === ['pdf', 'zip'], wp_json_encode($s['download_extensions']));
    check('a rule round-trips, the selector\'s own | kept', $s['rules'] === [['selector' => 'a.cta | .x', 'event' => 'cta_click']], wp_json_encode($s['rules']));

    [$status, $again] = call('PUT', 'umami', ['settings' => $s]);
    check('what GET gives can be PUT back unchanged', $status === 200 && $again['settings'] === $s && $again['cache_purged'] === false, wp_json_encode($again));

    [$status, $data] = call('PUT', 'umami', ['enabled' => false]);
    check('switched off, the settings kept', $status === 200 && $data['enabled'] === false && $data['settings']['website_id'] === ID, wp_json_encode($data));
    [$status, $data] = call('PUT', 'umami', ['settings' => ['website_id' => null]]);
    check('null clears the website ID', $status === 200 && $data['settings']['website_id'] === '', wp_json_encode($data));
    check('/status then reports none', (new StatusCollector())->collect()['umami'] === ['module_enabled' => false, 'website_id' => null]);

    // The settings page goes through the same validation.
    $clean = UmamiModule::clean_settings(['website_id' => ID, 'rules' => "a.x | ok_event\nbroken line", 'woo_purchase' => '1']);
    check('the form\'s lines: one rule kept, one skipped', !is_wp_error($clean) && count($clean['settings']['rules']) === 1 && $clean['skipped'] === 1 && $clean['settings']['woo_purchase'] === true);
} finally {
    if ($original === null) {
        delete_option(Settings::OPTION_KEY);
    } else {
        update_option(Settings::OPTION_KEY, $original, false);
    }
}

echo $failures ? "$failures failed\n" : "all ok\n";
exit($failures ? 1 : 0);
