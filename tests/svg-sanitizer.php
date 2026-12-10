<?php
/**
 * The SVG upload sanitizer, without WordPress:
 *   php tests/svg-sanitizer.php
 *
 * Each case is something that ran code or loaded another document through a
 * denylist of <script> and on*; the last ones are ordinary exports that must
 * come through looking the same.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/src/Autoloader.php';
\Valolink\Plugin\Autoloader::register();
use Valolink\Plugin\Modules\Toolbox\SvgSanitizer;

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "\n     " . $detail) . "\n";
    if (!$ok) {
        $failures++;
    }
}
function svg(string $inner, string $root_attrs = ''): string
{
    return '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10" ' . $root_attrs . '>' . $inner . '</svg>';
}
/** The sanitized file must not contain $needle (case-insensitive). */
function gone(string $name, string $source, string $needle): void
{
    $out = SvgSanitizer::sanitize($source);
    check($name, $out !== null && stripos($out, $needle) === false, (string) $out);
}
function kept(string $name, string $source, string $needle): void
{
    $out = SvgSanitizer::sanitize($source);
    check($name, $out !== null && str_contains($out, $needle), (string) $out);
}

gone('script element', svg('<script>alert(1)</script>'), 'alert');
gone('handler on the root element', svg('<rect/>', 'onload="alert(1)"'), 'alert');
gone('handler on a child', svg('<rect onclick="alert(1)"/>'), 'alert');
gone('foreignObject', svg('<foreignObject><body xmlns="http://www.w3.org/1999/xhtml"><iframe src="x"/></body></foreignObject>'), 'iframe');
gone('javascript: link', svg('<a xlink:href="javascript:alert(1)"><rect/></a>'), 'alert');
gone('javascript: link with whitespace in the scheme', svg("<a href=\"java\tscript:alert(1)\"><rect/></a>"), 'alert');
gone('set writing a link', svg('<a><set attributeName="href" to="javascript:alert(1)"/><rect/></a>'), 'alert');
gone('animate writing a link', svg('<a><animate attributeName="xlink:href" values="javascript:alert(1)"/><rect/></a>'), 'alert');
gone('use of an embedded document', svg('<use href="data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=#x"/>'), 'data:');
gone('image with an embedded SVG', svg('<image href="data:image/svg+xml;base64,PHN2Zz48L3N2Zz4="/>'), 'data:');
gone('style @import', svg('<style>@import url(https://evil.example/x.css); .a{fill:red}</style>'), 'evil');
gone('style url() to another host', svg('<style>.a{background:url(https://evil.example/t.gif)}</style>'), 'evil');
gone('style attribute url() to another host', svg('<rect style="fill:url(https://evil.example/t.svg#a)"/>'), 'evil');
gone('escaped CSS', svg('<style>@\\69mport url(https://evil.example/x.css);</style>'), 'evil');
gone('escaped url() in CSS', svg('<style>.a{background:\\75rl(https://evil.example/t.gif)}</style>'), 'evil');
gone('use of another document', svg('<use href="https://evil.example/x.svg#id"/>'), 'evil');
gone('use of a relative document', svg('<use xlink:href="other.svg#id"/>'), 'other.svg');
gone('feImage from another host', svg('<filter id="f"><feImage href="https://evil.example/t.png"/></filter>'), 'evil');
gone('image from another host', svg('<image href="https://evil.example/t.png"/>'), 'evil');
gone('fill from another document', svg('<rect fill="url(https://evil.example/x.svg#g)"/>'), 'evil');
gone('set writing a link through its own XLink prefix', '<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="http://www.w3.org/1999/xlink"><a><set attributeName="x:href" to="https://evil.example/"/><rect/></a></svg>', 'evil');
gone('set writing a style', svg('<rect><set attributeName="style" to="background:url(https://evil.example/t.gif)"/></rect>'), 'evil');
gone('set writing a fill from another document', svg('<rect><set attributeName="fill" to="url(https://evil.example/x.svg#g)"/></rect>'), 'evil');
gone('processing instruction', '<?xml version="1.0"?><?xml-stylesheet href="https://evil.example/x.css"?>' . svg('<rect/>'), 'evil');
gone('unknown element', svg('<iframe src="https://evil.example"/>'), 'evil');
gone('editor metadata', svg('<sodipodi:namedview xmlns:sodipodi="http://sodipodi.sourceforge.net/DTD/sodipodi-0.dtd" pagecolor="#fff"/><rect/>'), 'sodipodi:namedview');

$entity = '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x "<script>alert(1)</script>">]>' . svg('&x;<rect/>');
gone('script inside an entity', $entity, 'alert');
$external = '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/hostname">]>' . svg('<text>[&x;]</text>');
$out = SvgSanitizer::sanitize($external);
check('external entity is not read', $out === null || str_contains($out, '[]'), (string) $out);

check('not an SVG is refused', SvgSanitizer::sanitize('<html><body/></html>') === null);
check('broken XML is refused', SvgSanitizer::sanitize('<svg><rect></svg>') === null);

// What must survive.
kept('paths and presentation attributes', svg('<path d="M0 0L10 10" fill="#f00" stroke-width="2" class="a" id="metadata:1"/>'), 'd="M0 0L10 10" fill="#f00" stroke-width="2" class="a" id="metadata:1"');
kept('gradient reference in an attribute', svg('<defs><linearGradient id="g"><stop offset="0" stop-color="#fff"/></linearGradient></defs><rect fill="url(#g)"/>'), 'fill="url(#g)"');
kept('gradient reference in a style attribute', svg('<rect style="fill:url(#g);opacity:.5"/>'), 'style="fill:url(#g);opacity:.5"');
kept('style element', svg('<style>.st0{fill:#1A1A1A;}</style><rect class="st0"/>'), '.st0{fill:#1A1A1A;}');
kept('use of a symbol in the file', svg('<symbol id="s"><rect/></symbol><use xlink:href="#s"/>'), 'xlink:href="#s"');
kept('embedded bitmap', svg('<image href="data:image/png;base64,iVBORw0KGgo="/>'), 'data:image/png;base64,iVBORw0KGgo=');
kept('filter primitives', svg('<filter id="f"><feGaussianBlur stdDeviation="2"/></filter>'), 'feGaussianBlur');
kept('animation of a drawing attribute', svg('<circle r="1"><animate attributeName="r" values="1;3;1" dur="1s" repeatCount="indefinite"/></circle>'), 'attributeName="r"');
kept('link to a web page', svg('<a href="https://valolink.fi/"><rect/></a>'), 'href="https://valolink.fi/"');
kept('title and text', svg('<title>Logo</title><text x="1" y="2">Hei <tspan>maailma</tspan></text>'), '<tspan>maailma</tspan>');
// Old Illustrator exports name their namespaces through entities.
$illustrator = '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY ns_svg "http://www.w3.org/2000/svg">]><svg xmlns="&ns_svg;" viewBox="0 0 1 1"><rect width="1" height="1"/></svg>';
kept('Illustrator namespace entities', $illustrator, 'xmlns="http://www.w3.org/2000/svg"');

exit($failures === 0 ? 0 : 1);
