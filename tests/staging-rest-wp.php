<?php
/**
 * "Require login" on a staging copy and the REST API, against a real WordPress:
 *   WP_LOAD=/path/to/wp-load.php php tests/staging-rest-wp.php
 *
 * Guests are refused, but EngineLink and Accesslink sign in with a Bearer key
 * their routes check themselves, and a visitor with the bypass cookie needs
 * the REST calls of the pages they were let in to see. Writes nothing: the
 * settings come through a pre_option filter.
 */
declare(strict_types=1);

$load = getenv('WP_LOAD');
if (!$load || !is_file($load)) {
    fwrite(STDERR, "Set WP_LOAD to a WordPress wp-load.php\n");
    exit(2);
}
$_SERVER['HTTP_HOST'] ??= 'localhost';
require $load;
require dirname(__DIR__) . '/src/Autoloader.php';
\Valolink\Plugin\Autoloader::register();
use Valolink\Plugin\Modules\Staging\StagingModule;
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

add_filter('pre_option_' . Settings::OPTION_KEY, static fn (): array => ['modules' => [
    StagingModule::MODULE_ID => ['enabled' => true, 'settings' => [
        'force_staging' => true,
        'require_login' => true,
        'bypass_token'  => 'abc123abc123',
    ]],
]]);

$module = new StagingModule(new Settings());
wp_set_current_user(0);

function refused(StagingModule $module, string $route, string $authorization = '', string $cookie = ''): bool
{
    unset($_SERVER['HTTP_AUTHORIZATION'], $_COOKIE[StagingModule::BYPASS_COOKIE_NAME]);
    if ($authorization !== '') {
        $_SERVER['HTTP_AUTHORIZATION'] = $authorization;
    }
    if ($cookie !== '') {
        $_COOKIE[StagingModule::BYPASS_COOKIE_NAME] = $cookie;
    }
    $GLOBALS['wp']->query_vars['rest_route'] = $route;

    return is_wp_error($module->block_unauthenticated_rest(null));
}

check('a guest is refused', refused($module, '/wp/v2/posts'));
check('a guest with a Bearer header is refused outside our namespaces', refused($module, '/wp/v2/posts', 'Bearer x'));
check('EngineLink with a key reaches its route', !refused($module, '/enginelink/v1/status', 'Bearer x'));
check('Accesslink with a key reaches its route', !refused($module, '/accesslink/v1/changes', 'Bearer x'));
check('our namespaces without a key are refused', refused($module, '/enginelink/v1/status'));
check('basic auth is not a key', refused($module, '/accesslink/v1/changes', 'Basic eDp5'));
check('a look-alike namespace is refused', refused($module, '/enginelink/v10/status', 'Bearer x'));
check('the bypass cookie lets REST through', !refused($module, '/valolink/v1/form-guard/token', '', 'abc123abc123'));
check('a wrong bypass cookie does not', refused($module, '/valolink/v1/form-guard/token', '', 'nope'));

$user = get_users(['number' => 1, 'fields' => 'ID'])[0] ?? 0;
if ($user) {
    wp_set_current_user((int) $user);
    check('a signed-in user passes', !refused($module, '/wp/v2/posts'));
    wp_set_current_user(0);
}

$error = new WP_Error('other', 'x');
check('an earlier error is kept', $module->block_unauthenticated_rest($error) === $error);

exit($failures === 0 ? 0 : 1);
