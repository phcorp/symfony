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
        $probe = $factory->createElementNS(Namespaces::HTML, 'span');
        $probe->setAttribute('class', 'RendererModeProbe');
        $document->adoptNode($probe);

        return self::$standards[$document] = !$probe->matches('.renderermodeprobe');
    }

    /**
     * Whether the document is in quirks mode: not in no-quirks mode, and without the doctype of limited-quirks mode, which
     * the probe does not tell apart.
     */
    public static function isQuirks(\Dom\HTMLDocument $document): bool
    {
        if (self::isDefinitelyStandards($document)) {
            return false;
        }
        if (null === $doctype = $document->doctype) {
            return true;
        }
        $public = strtolower($doctype->publicId);

        return !str_starts_with($public, '-//w3c//dtd xhtml 1.0 frameset//')
            && !str_starts_with($public, '-//w3c//dtd xhtml 1.0 transitional//')
            && ('' === $doctype->systemId || !str_starts_with($public, '-//w3c//dtd html 4.01 frameset//') && !str_starts_with($public, '-//w3c//dtd html 4.01 transitional//'));
    }
}
