<?php

declare(strict_types=1);

namespace EventImporter\Sources\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * DOMDocument/DOMXPath helpers with a small CSS selector subset, so admins can type selectors.
 *
 * Selector syntax:
 *  - XPath if it starts with "/" or "(" (e.g. //div[@class="date"]);
 *  - otherwise CSS subset: tag, #id, .class, [attr], [attr=value], [attr*=value], [attr^=value],
 *    descendant (space) and child (>) combinators, groups separated by commas;
 *  - optional "@attr" suffix returns an attribute instead of text: "time.start@datetime", "a.more@href".
 */
final class Dom
{
    public static function load(string $html): DOMXPath
    {
        $doc      = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // Force UTF-8: DOMDocument assumes ISO-8859-1 without a meta charset.
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($doc);
    }

    /** @return list<DOMNode> */
    public static function query(DOMXPath $xpath, string $selector, ?DOMNode $context = null): array
    {
        [$selector] = self::splitAttribute($selector);
        if ($selector === '') {
            return [];
        }
        $expr  = self::toXPath($selector, $context !== null);
        $nodes = @$xpath->query($expr, $context);

        return $nodes === false ? [] : array_values(iterator_to_array($nodes));
    }

    /** Text (or attribute) of the first match. */
    public static function value(DOMXPath $xpath, string $selector, ?DOMNode $context = null): string
    {
        return self::values($xpath, $selector, $context)[0] ?? '';
    }

    /** @return list<string> */
    public static function values(DOMXPath $xpath, string $selector, ?DOMNode $context = null): array
    {
        [, $attribute] = self::splitAttribute($selector);
        $out = [];
        foreach (self::query($xpath, $selector, $context) as $node) {
            $value = $attribute !== null && $node instanceof DOMElement
                ? $node->getAttribute($attribute)
                : $node->textContent;
            $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
            if ($value !== '') {
                $out[] = $value;
            }
        }

        return $out;
    }

    public static function innerHtml(DOMNode $node): string
    {
        $html = '';
        foreach ($node->childNodes as $child) {
            $html .= (string) $node->ownerDocument?->saveHTML($child);
        }

        return $html;
    }

    public static function toXPath(string $selector, bool $relative = false): string
    {
        $selector = trim($selector);
        if ($selector === '' || $selector[0] === '/' || $selector[0] === '(' || str_starts_with($selector, './')) {
            return $selector;
        }

        $groups = [];
        foreach (explode(',', $selector) as $group) {
            $groups[] = self::groupToXPath(trim($group), $relative);
        }

        return implode(' | ', $groups);
    }

    /** @return array{0: string, 1: string|null} */
    private static function splitAttribute(string $selector): array
    {
        $selector = trim($selector);
        // "@attr" at the end, outside of [...] (XPath attribute steps like //a/@href are left as is).
        if (preg_match('/^(.*[^\/\[])@([a-zA-Z_:][-a-zA-Z0-9_:.]*)$/', $selector, $m) && !str_ends_with(rtrim($m[1]), '/')) {
            return [trim($m[1]), $m[2]];
        }

        return [$selector, null];
    }

    private static function groupToXPath(string $group, bool $relative): string
    {
        $tokens = preg_split('/\s*(>)\s*|\s+/', $group, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $xpath  = $relative ? './/' : '//';
        $first  = true;
        $axis   = '';

        foreach ($tokens as $token) {
            if ($token === '>') {
                $axis = '/';
                continue;
            }
            if (!$first) {
                $xpath .= $axis === '/' ? '/' : '//';
            }
            $xpath .= self::compoundToXPath($token);
            $first = false;
            $axis  = '';
        }

        return $xpath;
    }

    private static function compoundToXPath(string $compound): string
    {
        preg_match('/^[a-zA-Z][a-zA-Z0-9-]*|^\*/', $compound, $tag);
        $element    = $tag[0] ?? '*';
        $rest       = substr($compound, strlen($tag[0] ?? ''));
        $conditions = [];

        preg_match_all('/#([\w-]+)|\.([\w-]+)|\[([\w:-]+)(?:([*^$]?=)["\']?([^"\'\]]*)["\']?)?\]/', $rest, $parts, PREG_SET_ORDER);
        foreach ($parts as $part) {
            if (($part[1] ?? '') !== '') {
                $conditions[] = sprintf('@id="%s"', $part[1]);
            } elseif (($part[2] ?? '') !== '') {
                $conditions[] = sprintf('contains(concat(" ", normalize-space(@class), " "), " %s ")', $part[2]);
            } elseif (($part[3] ?? '') !== '') {
                $attr  = $part[3];
                $op    = $part[4] ?? '';
                $value = str_replace('"', '', $part[5] ?? '');
                $conditions[] = match ($op) {
                    '='     => sprintf('@%s="%s"', $attr, $value),
                    '*='    => sprintf('contains(@%s, "%s")', $attr, $value),
                    '^='    => sprintf('starts-with(@%s, "%s")', $attr, $value),
                    '$='    => sprintf('substring(@%1$s, string-length(@%1$s) - %2$d) = "%3$s"', $attr, strlen($value) - 1, $value),
                    default => '@' . $attr,
                };
            }
        }

        return $element . ($conditions ? '[' . implode(' and ', $conditions) . ']' : '');
    }
}
