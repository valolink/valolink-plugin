<?php
/**
 * The mixed content fixer's rewriting, without WordPress:
 *   php tests/mixed-content.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/src/Autoloader.php';
\Valolink\Plugin\Autoloader::register();
use Valolink\Plugin\Modules\Security\MixedContentFixer;

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "\n     " . $detail) . "\n";
    if (!$ok) {
        $failures++;
    }
}
function fixes(string $name, string $in, string $want, ?int $want_count = null): void
{
    $out = MixedContentFixer::fix($in, ['example.fi', 'www.example.fi'], $count);
    check($name, $out === $want, "got:  $out\n     want: $want");
    if ($want_count !== null) {
        check($name . ' (count)', $count === $want_count, "got $count, want $want_count");
    }
}

// Own host, anywhere in the page.
fixes('own link', '<a href="http://example.fi/yhteys/">x</a>', '<a href="https://example.fi/yhteys/">x</a>', 1);
fixes('own www', '<a href="http://www.example.fi/">x</a>', '<a href="https://www.example.fi/">x</a>');
fixes('own, upper case', '<a href="HTTP://Example.FI/">x</a>', '<a href="https://Example.FI/">x</a>');
fixes('own JSON-escaped', '{"url":"http:\/\/example.fi\/wp-json\/"}', '{"url":"https:\/\/example.fi\/wp-json\/"}', 1);
fixes('own in text, sentence end', '<p>Osoite on http://example.fi.</p>', '<p>Osoite on https://example.fi.</p>');
fixes('own with port', 'src: http://example.fi:8080/a.js', 'src: https://example.fi:8080/a.js');
fixes('longer host is not ours', '<a href="http://example.fi.other.com/">x</a>', '<a href="http://example.fi.other.com/">x</a>', 0);
fixes('host with our name as prefix', '<a href="http://example.fineart.com/">x</a>', '<a href="http://example.fineart.com/">x</a>', 0);
fixes('subdomain is not ours', '<a href="http://shop.example.fi/">x</a>', '<a href="http://shop.example.fi/">x</a>', 0);

// Other hosts: resources only.
fixes('foreign link stays', '<a href="http://other.com/">x</a>', '<a href="http://other.com/">x</a>', 0);
fixes('foreign script', '<script src="http://cdn.other.com/a.js"></script>', '<script src="https://cdn.other.com/a.js"></script>', 1);
fixes('foreign img, single quotes', "<img src='http://other.com/a.jpg'>", "<img src='https://other.com/a.jpg'>");
fixes('foreign img, no quotes', '<img src=http://other.com/a.jpg>', '<img src=https://other.com/a.jpg>');
fixes('lazy src', '<img data-lazy-src="http://other.com/a.jpg">', '<img data-lazy-src="https://other.com/a.jpg">');
fixes('iframe', '<iframe src="http://player.other.com/1"></iframe>', '<iframe src="https://player.other.com/1"></iframe>');
fixes('video poster', '<video poster="http://other.com/p.jpg">', '<video poster="https://other.com/p.jpg">');
fixes('object data', '<object data="http://other.com/a.pdf">', '<object data="https://other.com/a.pdf">');
fixes('form action', '<form method="post" action="http://forms.other.com/s">', '<form method="post" action="https://forms.other.com/s">');
fixes(
    'srcset, every URL',
    '<img srcset="http://other.com/a.jpg 1x, http://other.com/b.jpg 2x">',
    '<img srcset="https://other.com/a.jpg 1x, https://other.com/b.jpg 2x">',
    2,
);
fixes(
    'lazy srcset',
    '<img data-lazy-srcset="http://other.com/a.jpg 1x, http://other.com/b.jpg 2x">',
    '<img data-lazy-srcset="https://other.com/a.jpg 1x, https://other.com/b.jpg 2x">',
    2,
);
fixes(
    'preload imagesrcset',
    '<link rel="preload" as="image" href="http://other.com/a.jpg" imagesrcset="http://other.com/a.jpg 1x, http://other.com/b.jpg 2x">',
    '<link rel="preload" as="image" href="https://other.com/a.jpg" imagesrcset="https://other.com/a.jpg 1x, https://other.com/b.jpg 2x">',
    3,
);
fixes('css @import', '<style>@import "http://fonts.other.com/css?family=Lato";</style>', '<style>@import "https://fonts.other.com/css?family=Lato";</style>', 1);
fixes("css @import ''", "<style>@import  'http://other.com/a.css' screen;</style>", "<style>@import  'https://other.com/a.css' screen;</style>", 1);
fixes('css @import url()', '<style>@import url(http://other.com/a.css);</style>', '<style>@import url(https://other.com/a.css);</style>', 1);
fixes('css url()','<div style="background:url(http://other.com/a.png)">', '<div style="background:url(https://other.com/a.png)">', 1);
fixes("css url('')", "<style>.a{background:url( 'http://other.com/a.png')}</style>", "<style>.a{background:url('https://other.com/a.png')}</style>");
fixes('stylesheet link', '<link rel="stylesheet" href="http://fonts.other.com/css">', '<link rel="stylesheet" href="https://fonts.other.com/css">', 1);
fixes('stylesheet link, href first', "<link href='http://fonts.other.com/css' rel='stylesheet'>", "<link href='https://fonts.other.com/css' rel='stylesheet'>");
fixes('icon link', '<link rel="shortcut icon" href="http://other.com/f.ico">', '<link rel="shortcut icon" href="https://other.com/f.ico">');
fixes('profile link stays', '<link rel="profile" href="http://gmpg.org/xfn/11">', '<link rel="profile" href="http://gmpg.org/xfn/11">', 0);
fixes('foreign canonical stays', '<link rel="canonical" href="http://other.com/a/">', '<link rel="canonical" href="http://other.com/a/">', 0);
fixes('svg xmlns stays', '<svg xmlns="http://www.w3.org/2000/svg"><use xlink:href="#a"/></svg>', '<svg xmlns="http://www.w3.org/2000/svg"><use xlink:href="#a"/></svg>', 0);
fixes('schema.org context stays', '{"@context":"http://schema.org"}', '{"@context":"http://schema.org"}', 0);
fixes('data-src-like attribute name stays', '<a data-source="http://other.com/">x</a>', '<a data-source="http://other.com/">x</a>', 0);

// Already fine, and odd input.
fixes('https untouched', '<img src="https://example.fi/a.jpg">', '<img src="https://example.fi/a.jpg">', 0);
fixes('empty', '', '', 0);
$big = '<html>' . str_repeat('<p>' . str_repeat('a', 2000) . '</p><img src="http://example.fi/a.jpg">', 2000) . '</html>';
$out = MixedContentFixer::fix($big, ['example.fi'], $count);
check('5 MB page', $count === 2000 && !str_contains($out, 'http://'), "count $count");
check('no own hosts given', MixedContentFixer::fix('<a href="http://example.fi/">x</a><img src="http://example.fi/a.jpg">', []) === '<a href="http://example.fi/">x</a><img src="https://example.fi/a.jpg">');

echo $failures === 0 ? "\nAll passed\n" : "\n$failures failed\n";
exit($failures === 0 ? 0 : 1);
