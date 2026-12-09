<?php
/**
 * The loader's second look at login_init, without WordPress:
 *   php tests/late-login.php
 *
 * A moved login URL (WPS Hide Login) is served through index.php, so the
 * request looks like the frontend at boot and login-only modules sit out.
 * They must register once wp-login.php fires login_init, and only then.
 */
declare(strict_types=1);

$hooks = [];
function add_action(string $hook, callable $callback, int $priority = 10): void
{
    global $hooks;
    $hooks[$hook][] = $callback;
}
function get_option(string $key, mixed $default = false): mixed
{
    return ['modules' => [
        'login_only' => ['enabled' => true],
        'admin_only' => ['enabled' => true],
        'always'     => ['enabled' => true],
        'throws'     => ['enabled' => true],
    ]];
}

require dirname(__DIR__) . '/src/Autoloader.php';
\Valolink\Plugin\Autoloader::register();
use Valolink\Plugin\Context;
use Valolink\Plugin\Loader;
use Valolink\Plugin\Module;
use Valolink\Plugin\ModuleManifest;
use Valolink\Plugin\Registry;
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

abstract class CountingModule implements Module
{
    /** @var array<string, int> */
    public static array $registered = [];

    public function register(): void
    {
        self::$registered[static::class] = (self::$registered[static::class] ?? 0) + 1;
    }

    public function uninstall(): void {}
}
final class LoginOnly extends CountingModule
{
    public function should_load(Context $context): bool
    {
        return $context->is_admin || $context->is_login;
    }
}
final class AdminOnly extends CountingModule
{
    public function should_load(Context $context): bool
    {
        return $context->is_admin;
    }
}
final class Always extends CountingModule
{
    public function should_load(Context $context): bool
    {
        return true;
    }
}
final class ThrowsAtLogin extends CountingModule
{
    public function should_load(Context $context): bool
    {
        if ($context->is_login) {
            throw new \RuntimeException('boom');
        }
        return false;
    }
}

function context(bool $is_login, bool $is_frontend): Context
{
    return new Context(
        is_admin: false,
        is_ajax: false,
        ajax_action: null,
        is_rest: false,
        rest_route: null,
        is_cron: false,
        is_cli: false,
        is_login: $is_login,
        is_frontend: $is_frontend,
    );
}
function boot(Context $context): void
{
    global $hooks;
    $hooks = [];
    CountingModule::$registered = [];

    $registry = new Registry();
    // ThrowsAtLogin sits before LoginOnly: its failure must not stop the rest.
    foreach (['throws' => ThrowsAtLogin::class, 'login_only' => LoginOnly::class, 'admin_only' => AdminOnly::class, 'always' => Always::class] as $id => $class) {
        $registry->register(new ModuleManifest($id, static fn () => $id, static fn () => '', $class));
    }
    (new Loader(new Settings(), $registry, $context))->load();
}
function fire_login_init(): void
{
    global $hooks;
    foreach ($hooks['login_init'] ?? [] as $callback) {
        $callback();
    }
}

ini_set('error_log', '/dev/null');

// A moved login URL: frontend at boot, wp-login.php included later.
boot(context(is_login: false, is_frontend: true));
check('frontend boot: login-only module sits out', !isset(CountingModule::$registered[LoginOnly::class]));
check('frontend boot: always-on module registered', (CountingModule::$registered[Always::class] ?? 0) === 1);
fire_login_init();
check('login_init: login-only module registers', (CountingModule::$registered[LoginOnly::class] ?? 0) === 1);
check('login_init: admin-only module still sits out', !isset(CountingModule::$registered[AdminOnly::class]));
check('login_init: always-on module not registered twice', CountingModule::$registered[Always::class] === 1);
fire_login_init();
check('login_init twice: nothing registers twice', CountingModule::$registered[LoginOnly::class] === 1);

// A frontend page that never becomes the login screen.
boot(context(is_login: false, is_frontend: true));
check('frontend page: login-only module never registers', !isset(CountingModule::$registered[LoginOnly::class]));

// wp-login.php itself: registered at boot, nothing left for login_init.
boot(context(is_login: true, is_frontend: false));
check('wp-login.php: login-only module registered at boot', (CountingModule::$registered[LoginOnly::class] ?? 0) === 1);
fire_login_init();
check('wp-login.php: not registered again at login_init', CountingModule::$registered[LoginOnly::class] === 1);

$late = context(is_login: false, is_frontend: true)->as_login();
check('as_login: login, not frontend', $late->is_login && !$late->is_frontend);

echo $failures === 0 ? "\nall passed\n" : "\n$failures failed\n";
exit($failures === 0 ? 0 : 1);
