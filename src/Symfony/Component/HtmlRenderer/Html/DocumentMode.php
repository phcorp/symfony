<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Html;

/**
 * Observes definite no-quirks mode through the native selector engine.
 *
 * False also includes limited-quirks mode on supported PHP versions; this is not a complete document-mode API.
 *
 * @internal
 */
final class DocumentMode
{
    /** @var \WeakMap<\Dom\HTMLDocument, bool>|null */
    private static ?\WeakMap $standards = null;

    public static function isDefinitelyStandards(\Dom\HTMLDocument $document): bool
    {
        self::$standards ??= new \WeakMap();
        if (null !== $standards = self::$standards[$document] ?? null) {
            return $standards;
        }

        // The parser mode is immutable, unlike the doctype. The probe never enters the source or visual tree.
        // Adoption preserves the native probe object without using the source document's registered node classes.
        $factory = \Dom\HTMLDocument::createEmpty();
        $probe = $factory->createElementNS('http://www.w3.org/1999/xhtml', 'span');
        $probe->setAttribute('class', 'RendererModeProbe');
        $document->adoptNode($probe);

        return self::$standards[$document] = !$probe->matches('.renderermodeprobe');
    }
}
