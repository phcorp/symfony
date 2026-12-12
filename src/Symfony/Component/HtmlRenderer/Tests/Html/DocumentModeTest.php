<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Html\DocumentMode;

class DocumentModeTest extends TestCase
{
    #[DataProvider('documents')]
    public function testObservesNativeModeWithoutChangingTheSource(string $html, int $options, string $operation, bool $standards, ?array $doctype)
    {
        $document = 'empty' === $operation ? \Dom\HTMLDocument::createEmpty() : \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR | $options);
        if ('clone' === $operation) {
            $document = $document->cloneNode(true);
            // Observe the native clone directly, whether it preserves or resets its source mode.
            $cloneSource = $document->saveHtml();
            $control = $document->createElementNS('http://www.w3.org/1999/xhtml', 'span');
            $control->setAttribute('class', 'IndependentCloneMode');
            self::assertTrue($control->matches('.IndependentCloneMode'));
            $standards = !$control->matches('.independentclonemode');
            self::assertSame($cloneSource, $document->saveHtml());
        } elseif ('doctype-mutation' === $operation) {
            if (null !== $document->doctype) {
                $document->removeChild($document->doctype);
                $doctype = null;
            } else {
                $document->prepend($document->importNode($document->implementation->createDocumentType('html', '', ''), true));
                $doctype = ['html', '', ''];
            }
        }
        $source = $document->saveHtml();
        $root = $document->documentElement;
        $children = $document->childNodes->length;

        self::assertSame($standards, DocumentMode::isDefinitelyStandards($document));
        self::assertSame($standards, DocumentMode::isDefinitelyStandards($document));
        self::assertSame($source, $document->saveHtml());
        self::assertSame($root, $document->documentElement);
        self::assertSame($children, $document->childNodes->length);
        self::assertSame($doctype, null === $document->doctype ? null : [$document->doctype->name, $document->doctype->publicId, $document->doctype->systemId]);
        self::assertSame('empty' === $operation || $options ? null : 'http://www.w3.org/1999/xhtml', $root?->namespaceURI);
    }

    public function testRegisteredElementMethodsCannotReportTheParserMode()
    {
        foreach ([['<!doctype html><p>x</p>', true], ['<p>x</p>', false]] as [$html, $standards]) {
            $document = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
            $root = $document->documentElement;
            $children = $document->childNodes->length;
            $source = $document->saveHtml();
            $document->registerNodeClass(\Dom\HTMLElement::class, DocumentModeRegisteredElement::class);
            DocumentModeRegisteredElement::$matchesCalls = DocumentModeRegisteredElement::$attributeCalls = DocumentModeRegisteredElement::$destructors = 0;

            self::assertSame($standards, DocumentMode::isDefinitelyStandards($document));
            self::assertSame($standards, DocumentMode::isDefinitelyStandards($document));
            self::assertSame(0, DocumentModeRegisteredElement::$matchesCalls);
            self::assertSame(0, DocumentModeRegisteredElement::$attributeCalls);
            self::assertSame(0, DocumentModeRegisteredElement::$destructors);
            self::assertSame($source, $document->saveHtml());
            self::assertSame($root, $document->documentElement);
            self::assertSame($children, $document->childNodes->length);
            $document->registerNodeClass(\Dom\HTMLElement::class, null);
            self::assertSame($standards, DocumentMode::isDefinitelyStandards($document));
            $document->registerNodeClass(\Dom\HTMLElement::class, DocumentModeRegisteredElement::class);
            self::assertSame($standards, DocumentMode::isDefinitelyStandards($document));
            self::assertSame(0, DocumentModeRegisteredElement::$matchesCalls);
            self::assertSame(0, DocumentModeRegisteredElement::$attributeCalls);
            self::assertSame(0, DocumentModeRegisteredElement::$destructors);
        }
    }

    public static function documents(): iterable
    {
        $cases = [
            'html5' => ['<!doctype html><p>x</p>', true, ['html', '', '']],
            'no doctype' => ['<p>x</p>', false, null],
            'legacy compat' => ['<!doctype html SYSTEM "about:legacy-compat"><p>x</p>', true, ['html', '', 'about:legacy-compat']],
            'HTML4 strict' => ['<!doctype html PUBLIC "-//W3C//DTD HTML 4.01//EN" "http://www.w3.org/TR/html4/strict.dtd"><p>x</p>', true, ['html', '-//W3C//DTD HTML 4.01//EN', 'http://www.w3.org/TR/html4/strict.dtd']],
            'limited quirks remains unknown' => ['<!doctype html PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN" "http://www.w3.org/TR/html4/loose.dtd"><p>x</p>', false, ['html', '-//W3C//DTD HTML 4.01 Transitional//EN', 'http://www.w3.org/TR/html4/loose.dtd']],
            'quirks transitional' => ['<!doctype html PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN"><p>x</p>', false, ['html', '-//W3C//DTD HTML 4.01 Transitional//EN', '']],
            'malformed looks like HTML5 doctype' => ['<!doctype html PUBLIC><p>x</p>', false, ['html', '', '']],
        ];
        foreach ([0, \Dom\HTML_NO_DEFAULT_NS] as $options) {
            foreach ($cases as $name => [$html, $standards, $doctype]) {
                foreach (['original', 'clone', 'doctype-mutation'] as $operation) {
                    yield $name.' '.$options.' '.$operation => [$html, $options, $operation, $standards, $doctype];
                }
            }
        }
        yield 'programmatically created empty document' => ['', 0, 'empty', true, null];
    }
}

class DocumentModeRegisteredElement extends \Dom\HTMLElement
{
    public static int $matchesCalls = 0;
    public static int $attributeCalls = 0;
    public static int $destructors = 0;

    public function setAttribute(string $qualifiedName, string $value): void
    {
        ++self::$attributeCalls;
        parent::setAttribute($qualifiedName, $value);
    }

    public function matches(string $selectors): bool
    {
        ++self::$matchesCalls;

        return false;
    }

    public function __destruct()
    {
        ++self::$destructors;
    }
}
