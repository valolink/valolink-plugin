<?php

declare(strict_types=1);

namespace Valolink\Plugin\Modules\Staging;

/**
 * The staging copy's own sign-in page, shown in place of wp-login.php when
 * "Require login" is on. Any frontend URL carrying `?valolink_login` renders
 * it; `?valolink_login=<username>` pre-fills the username. A successful
 * sign-in is a real WordPress login (wp_signon(), so the failed-login limit
 * and every `authenticate` filter apply) and lands on the URL the form was
 * shown at, without the parameter: the front page for a plain link, never
 * wp-admin.
 *
 * wp-login.php stays as it is for everything else (lost password, 2FA
 * plugins that draw their own step there).
 */
final class LoginPage
{
    public const PARAM = 'valolink_login';

    /** The sign-in page for a URL of this site; that URL is where the visitor lands afterwards. */
    public static function url(string $for_url, string $username = ''): string
    {
        return add_query_arg(self::PARAM, rawurlencode($username), remove_query_arg(self::PARAM, $for_url));
    }

    /** template_redirect, before the login requirement redirects anywhere. */
    public function handle(): void
    {
        if (!isset($_GET[self::PARAM])) {
            return;
        }

        $current = home_url(add_query_arg(null, null));
        $target  = wp_validate_redirect(remove_query_arg(self::PARAM, $current), home_url('/'));

        if (is_user_logged_in()) {
            wp_safe_redirect($target);
            exit;
        }

        $username = is_string($_GET[self::PARAM]) ? sanitize_text_field(wp_unslash($_GET[self::PARAM])) : '';
        $error    = '';

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['log'], $_POST['pwd'])) {
            $username = is_string($_POST['log']) ? sanitize_text_field(wp_unslash($_POST['log'])) : '';
            // Reads log / pwd / rememberme from the POST itself, as wp-login.php does.
            $user = wp_signon([], is_ssl());
            if (!is_wp_error($user)) {
                wp_safe_redirect($target);
                exit;
            }
            // The same filter wp-login.php shows its errors through, so the
            // generic-error toggle and the failed-login limit keep their say.
            $error = (string) apply_filters('login_errors', $user->get_error_message());
            if (trim($error) === '') {
                $error = self::text('empty');
            }
        }

        $this->render($current, $username, $error);
        exit;
    }

    private function render(string $action, string $username, string $error): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        status_header(200);
        header('Content-Type: text/html; charset=' . get_bloginfo('charset'));
        header('X-Robots-Tag: noindex, nofollow');

        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        // Core's own strings (no text domain), so they follow the site language.
        $title = __('Log In');
        ?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html($title . ' · ' . $site); ?></title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:#f3f4f6;color:#1f2937;font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
main{width:100%;max-width:380px;background:#fff;border-radius:12px;padding:32px;box-shadow:0 1px 3px rgba(0,0,0,.08),0 8px 24px rgba(0,0,0,.06)}
h1{margin:0 0 4px;font-size:22px;line-height:1.3}
.note{margin:0 0 24px;color:#6b7280;font-size:14px}
label{display:block;margin:0 0 6px;font-size:14px;font-weight:600}
input[type=text],input[type=password]{width:100%;margin:0 0 16px;padding:10px 12px;border:1px solid #d1d5db;border-radius:8px;font:inherit;color:inherit;background:#fff}
input:focus-visible,button:focus-visible{outline:2px solid #2563eb;outline-offset:2px}
.remember{display:flex;align-items:center;gap:8px;margin:0 0 20px;font-weight:400}
button{width:100%;padding:11px 16px;border:0;border-radius:8px;background:#111827;color:#fff;font:inherit;font-weight:600;cursor:pointer}
button:hover{background:#374151}
.error{margin:0 0 20px;padding:10px 12px;border-radius:8px;background:#fef2f2;color:#991b1b;font-size:14px}
.error a{color:inherit}
</style>
</head>
<body>
<main>
    <h1><?php echo esc_html($site); ?></h1>
    <p class="note"><?php echo esc_html(self::text('note')); ?></p>
    <?php if ($error !== '') : ?>
        <div class="error" role="alert"><?php echo wp_kses($error, ['strong' => [], 'a' => ['href' => []], 'br' => []]); ?></div>
    <?php endif; ?>
    <form method="post" action="<?php echo esc_url($action); ?>">
        <label for="valolink-login-user"><?php esc_html_e('Username or Email Address'); ?></label>
        <input id="valolink-login-user" type="text" name="log" value="<?php echo esc_attr($username); ?>"
               autocomplete="username" autocapitalize="none" spellcheck="false" required<?php echo $username === '' ? ' autofocus' : ''; ?>>
        <label for="valolink-login-pass"><?php esc_html_e('Password'); ?></label>
        <input id="valolink-login-pass" type="password" name="pwd" autocomplete="current-password" required<?php echo $username !== '' ? ' autofocus' : ''; ?>>
        <label class="remember"><input type="checkbox" name="rememberme" value="forever" checked> <?php esc_html_e('Remember Me'); ?></label>
        <button type="submit"><?php echo esc_html($title); ?></button>
    </form>
</main>
</body>
</html>
        <?php
    }

    /**
     * The plugin has no translation files and our sites are Finnish, so the
     * page's own texts are chosen by locale here.
     */
    private static function text(string $key): string
    {
        $fi = str_starts_with(determine_locale(), 'fi');

        return match ($key) {
            'note'  => $fi ? 'Tämä on sivuston testiversio. Kirjaudu sisään nähdäksesi sen.' : 'This is a test version of the site. Log in to view it.',
            default => $fi ? 'Kirjautuminen ei onnistunut. Tarkista käyttäjätunnus ja salasana.' : 'Could not log in. Check the username and password.',
        };
    }
}
