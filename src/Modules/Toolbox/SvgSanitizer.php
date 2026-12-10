<?php

declare(strict_types=1);

namespace Valolink\Plugin\Modules\Toolbox;

/**
 * Makes an uploaded SVG safe to serve from the media library.
 *
 * Elements are an allowlist: what is not a drawing element goes, with its
 * children (script, foreignObject, editor metadata, anything unknown).
 * Attributes are too many to list, so those are a denylist of the ways one
 * can run code or pull in another document: on* handlers, script URLs,
 * links to anything but a fragment, a web address or a bitmap, and
 * animations that write a link or a handler.
 *
 * The file's own entities are expanded before the scrub, because an entity
 * can hold markup the browser would only see afterwards; nothing outside the
 * file is ever loaded. No WordPress needed: php tests/svg-sanitizer.php.
 */
final class SvgSanitizer
{
    private const ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'switch', 'view', 'a',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'textpath', 'title', 'desc',
        'lineargradient', 'radialgradient', 'stop', 'pattern', 'clippath', 'mask', 'marker', 'filter',
        'image', 'style',
        'animate', 'animatetransform', 'animatemotion', 'mpath', 'set',
    ];

    private const ANIMATIONS = ['animate', 'animatetransform', 'animatemotion', 'set'];

    /** Returns the sanitized SVG, or null when it cannot be parsed as one. */
    public static function sanitize(string $svg): ?string
    {
        if (!class_exists(\DOMDocument::class)) {
            return null;
        }

        $previous_errors = libxml_use_internal_errors(true);
        // With entity substitution on, libxml would also fetch external
        // entities (file://, http://). This loader answers every such request
        // with nothing; libxml's own limits stop entity bombs.
        libxml_set_external_entity_loader(static fn () => null);
        try {
            $doc = new \DOMDocument();
            $doc->preserveWhiteSpace = true;
            $doc->formatOutput       = false;
            $loaded = $doc->loadXML($svg, LIBXML_NONET | LIBXML_NOENT);
        } catch (\Throwable $e) {
            $loaded = false;
        } finally {
            libxml_set_external_entity_loader(null);
            libxml_clear_errors();
            libxml_use_internal_errors($previous_errors);
        }

        $root = $loaded ? $doc->documentElement : null;
        if ($root === null || strtolower($root->localName ?? '') !== 'svg') {
            return null;
        }

        self::scrub_attributes($root);
        self::scrub_children($root);

        // Without the doctype: its entities are expanded, and an external
        // subset is one more address for a browser to fetch.
        $output = $doc->saveXML($root);
        return $output === false ? null : '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $output . "\n";
    }

    private static function scrub_children(\DOMNode $node): void
    {
        // A copy, since nodes are removed while walking.
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof \DOMElement) {
                if (!self::element_allowed($child)) {
                    $node->removeChild($child);
                    continue;
                }
                self::scrub_attributes($child);
                if (strtolower($child->localName ?? '') === 'style') {
                    $child->textContent = self::scrub_css($child->textContent);
                    continue;
                }
                self::scrub_children($child);
            } elseif (!$child instanceof \DOMText && !$child instanceof \DOMComment) {
                // Processing instructions (xml-stylesheet), unexpanded entity references.
                $node->removeChild($child);
            }
        }
    }

    private static function element_allowed(\DOMElement $element): bool
    {
        $name = strtolower($element->localName ?? '');
        // Editor namespaces (inkscape:, sodipodi:, rdf:) carry nothing a browser draws.
        if ($element->prefix !== '' && $element->prefix !== 'svg') {
            return false;
        }
        if (!in_array($name, self::ELEMENTS, true) && !preg_match('/^fe[a-z]+$/', $name)) {
            return false;
        }
        if (in_array($name, self::ANIMATIONS, true)) {
            $target = strtolower(trim($element->getAttribute('attributeName')));
            // Any prefix can be bound to XLink (x:href), and a style can be written to load a file.
            if ($target === 'href' || str_ends_with($target, ':href') || $target === 'style' || str_starts_with($target, 'on')) {
                return false;
            }
        }
        return true;
    }

    private static function scrub_attributes(\DOMElement $element): void
    {
        $tag = strtolower($element->localName ?? '');

        foreach (iterator_to_array($element->attributes) as $attr) {
            $name  = strtolower($attr->localName ?? $attr->nodeName);
            $value = self::compact((string) $attr->nodeValue);

            if ($name === 'style') {
                $css = self::scrub_css((string) $attr->nodeValue);
                if ($css !== (string) $attr->nodeValue) {
                    $attr->nodeValue = '';
                    $attr->appendChild($attr->ownerDocument->createTextNode($css));
                }
                continue;
            }

            $drop = str_starts_with($name, 'on')
                || preg_match('/(?:javascript|vbscript|livescript):|(?<![a-z0-9_\-])data:(?!image\/(?:png|jpe?g|gif|webp)[;,])/', $value) === 1
                || ($name === 'href' && !self::link_allowed($value, $tag))
                // fill, filter, mask, clip-path and the animations that write them: this file's own ids only.
                || preg_match('/url\((?![\'"]?#)/', $value) === 1;

            if ($drop) {
                $element->removeAttributeNode($attr);
            }
        }
    }

    /**
     * A link out is for <a> alone. <image> takes an embedded bitmap, and
     * everything else that references (use, feImage, textPath, gradients)
     * only an id in this file: a web address there would pull another
     * document into the drawing.
     */
    private static function link_allowed(string $value, string $tag): bool
    {
        if ($value === '' || str_starts_with($value, '#')) {
            return true;
        }
        if ($tag === 'image') {
            return preg_match('/^data:image\/(?:png|jpe?g|gif|webp)[;,]/', $value) === 1;
        }
        if ($tag !== 'a') {
            return false;
        }
        // A web address or a relative path; no other scheme (data:, file:, blob: …).
        return preg_match('/^(?:https?:)?\/\//', $value) === 1 || !preg_match('/^[a-z][a-z0-9+.\-]*:/', $value);
    }

    /** Lowercased, without the whitespace and control characters browsers ignore inside a URL scheme. */
    private static function compact(string $value): string
    {
        return strtolower((string) preg_replace('/[\x00-\x20\x7f]+/', '', $value));
    }

    /** CSS cannot run code in a current browser, but it can load other files: no @import, no script URLs. */
    private static function scrub_css(string $css): string
    {
        // An escape can spell any blocked word (\75rl, @\69mport), so CSS with a backslash goes whole.
        $compact = self::compact($css);
        if (str_contains($css, '\\') || preg_match('/(?:javascript|vbscript):|expression\(|-moz-binding|behavior:/', $compact)) {
            return '';
        }
        $css = (string) preg_replace('/@import[^;]*;?/i', '', $css);
        // url() may only point inside this file (#gradient) or at an embedded bitmap.
        return (string) preg_replace_callback(
            '/url\(\s*([\'"]?)(.*?)\1\s*\)/is',
            static function (array $m): string {
                $target = self::compact($m[2]);
                return str_starts_with($target, '#') || preg_match('/^data:image\/(?:png|jpe?g|gif|webp)[;,]/', $target) ? $m[0] : 'none';
            },
            $css,
        );
    }
}
