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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Html\SelectMarkup;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class SelectMarkupStateTest extends TestCase
{
    private const HTML = '<x-host><template shadowrootmode="open"><select><option><b>x</b></option></select></template></x-host>';

    public function testPreservedMarkupHasAnAggregateByteLimit()
    {
        [$prepared, $tag] = SelectMarkup::prepare(self::HTML.self::HTML);
        $document = \Dom\HTMLDocument::createFromString($prepared, \LIBXML_NOERROR);
        if (null === $tag) {
            foreach ($document->querySelectorAll('template') as $template) {
                self::assertStringContainsString('<b>x</b>', $template->innerHTML);
            }

            return;
        }
        $this->expectException(\LengthException::class);
        new SelectMarkup(128)->restore($document, $tag);
    }

    public function testPruningDetachedTemplatesReleasesTheirWrappersAndBudget()
    {
        [$prepared, $tag] = SelectMarkup::prepare(self::HTML);
        $document = \Dom\HTMLDocument::createFromString($prepared, \LIBXML_NOERROR);
        $markup = new SelectMarkup(128);
        $markup->restore($document, $tag);
        $template = $document->querySelector('template');
        $reference = \WeakReference::create($template);
        $template->parentElement->remove();
        unset($template);
        if (null !== $tag) {
            self::assertNotNull($reference->get());
        }
        $markup->prune($document, []);
        while (gc_collect_cycles() > 0) {
        }
        self::assertNull($reference->get());
        $next = \Dom\HTMLDocument::createFromString($prepared, \LIBXML_NOERROR);
        $markup->restore($next, $tag);
        self::assertStringNotContainsString('html-renderer-select-', $next->saveHtml());
        self::assertSame('<select><option><b>x</b></option></select>', $markup->markup($next->querySelector('template'), $next->querySelector('template')->innerHTML));
    }

    public function testChangedNativeMarkupReleasesThePreservedSource()
    {
        [$prepared, $tag] = SelectMarkup::prepare(self::HTML);
        $document = \Dom\HTMLDocument::createFromString($prepared, \LIBXML_NOERROR);
        $markup = new SelectMarkup(128);
        $markup->restore($document, $tag);
        $template = $document->querySelector('template');
        $reference = \WeakReference::create($template);
        $template->innerHTML = '<select><option>plain</option></select>';
        self::assertSame($template->innerHTML, $markup->markup($template, $template->innerHTML));
        $template->parentElement->remove();
        unset($template);
        while (gc_collect_cycles() > 0) {
        }
        self::assertNull($reference->get());
    }

    public function testNativeDocumentsKeepTheirAlreadyParsedContent()
    {
        $document = \Dom\HTMLDocument::createFromString('<select><option><b>x</b></option></select>', \LIBXML_NOERROR);
        $source = $document->saveHtml();
        $rich = $document->querySelector('option b');
        $session = new HtmlRenderer()->createSession($document, new RenderingContext(300, 200));
        $session->render();
        self::assertSame($document, $session->getDocument());
        self::assertSame($source, $document->saveHtml());
        self::assertSame($rich, $document->querySelector('option b'));
        self::assertSame('x', $document->querySelector('option')->textContent);
    }

    public function testRawTextCommentsAndAttributeValuesDoNotRequirePreparation()
    {
        $html = '<style>p::before{content:"<select>"}</style><script>const html="<select></select>"</script><!-- <select> --><p title="<select>">text</p>';
        self::assertSame([$html, null], SelectMarkup::prepare($html));
    }

    public function testProgrammaticAttributeNamespacesSurviveRestoration()
    {
        [$prepared, $tag] = SelectMarkup::prepare('<select id="s"><option><b>x</b></option></select>');
        $document = \Dom\HTMLDocument::createFromString($prepared, \LIBXML_NOERROR);
        $document->querySelector('[id="s"]')->setAttributeNS('urn:renderer:example', 'example:name', 'kept');
        new SelectMarkup(128)->restore($document, $tag);
        $select = $document->querySelector('[id="s"]');
        self::assertSame('kept', $select->getAttributeNS('urn:renderer:example', 'name'));
        self::assertSame('example', $select->getAttributeNodeNS('urn:renderer:example', 'name')->prefix);
    }
}
