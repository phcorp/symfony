<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Resource;

/** @internal */
final class UrlResolver
{
    public static function baseOf(\Dom\Node $node): string
    {
        $base = $node->baseURI ?? '';
        $document = $node instanceof \Dom\Document ? $node : $node->ownerDocument;
        $documentURI = $document->documentURI ?? '';
        if ($document instanceof \Dom\HTMLDocument && ('' === $base || 'about:blank' === $base || $base === $documentURI)) {
            foreach ($document->getElementsByTagNameNS('http://www.w3.org/1999/xhtml', 'base') as $element) {
                if ($element->hasAttribute('href')) {
                    $base = $element->getAttribute('href') ?? '';
                    break;
                }
            }
        }
        if ('about:blank' === $base) {
            return $base;
        }
        if ($base === $documentURI) {
            return $base;
        }
        $base = trim($base);
        if ('' === $base || str_starts_with($base, '#')) {
            return $documentURI;
        }
        $parts = parse_url($documentURI);
        if (false !== $parts && self::isOpaque($parts) && !\is_string(parse_url($base, \PHP_URL_SCHEME))) {
            return $documentURI;
        }

        return self::resolve($base, $documentURI);
    }

    public static function resolve(string $reference, string $base): string
    {
        $reference = trim($reference);
        if ('' === $reference || str_starts_with($reference, '#') || preg_match('~^[a-z][a-z0-9+.-]*:~i', $reference)) {
            return $reference;
        }
        $parts = parse_url($base);
        if (false === $parts || '' === $base) {
            return $reference;
        }
        $scheme = isset($parts['scheme']) ? $parts['scheme'].':' : '';
        $authority = isset($parts['host']) ? '//'.(isset($parts['user']) ? $parts['user'].(isset($parts['pass']) ? ':'.$parts['pass'] : '').'@' : '').$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '') : '';
        $path = $parts['path'] ?? '';
        if (self::isOpaque($parts)) {
            return $reference;
        }
        if ('' === $authority && '' !== $scheme && str_starts_with($base, $scheme.'//')) {
            $authority = '//';
        }
        if (str_starts_with($reference, '//')) {
            return $scheme.$reference;
        }
        if (str_starts_with($reference, '?')) {
            return $scheme.$authority.$path.$reference;
        }
        $end = strcspn($reference, '?#');
        $suffix = substr($reference, $end);
        $reference = substr($reference, 0, $end);
        if (!str_starts_with($reference, '/')) {
            $slash = strrpos($path, '/');
            $directory = false === $slash ? ('' !== $authority ? '/' : '') : substr($path, 0, $slash + 1);
            $reference = $directory.$reference;
        }

        return $scheme.$authority.self::removeDotSegments($reference).$suffix;
    }

    private static function isOpaque(array $parts): bool
    {
        return isset($parts['scheme']) && !isset($parts['host']) && !str_starts_with($parts['path'] ?? '', '/');
    }

    private static function removeDotSegments(string $path): string
    {
        $absolute = str_starts_with($path, '/');
        $output = [];
        $segments = explode('/', $path);
        $last = \count($segments) - 1;
        foreach ($segments as $i => $segment) {
            if ('.' === $segment || '..' === $segment) {
                if ('..' === $segment) {
                    if ($output && '..' !== $output[\count($output) - 1] && !($absolute && 1 === \count($output))) {
                        array_pop($output);
                    } elseif (!$absolute) {
                        $output[] = '..';
                    }
                }
                if ($i === $last) {
                    $output[] = '';
                }
                continue;
            }
            $output[] = $segment;
        }

        return implode('/', $output);
    }
}
