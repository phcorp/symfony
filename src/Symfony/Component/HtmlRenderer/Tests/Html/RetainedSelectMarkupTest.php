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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

final class RetainedSelectMarkupTest extends TestCase
{
    public function testEverySelectKeepsItsRichOptions()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><select id="a"><option>A <b>one</b></option></select><select id="b"><option>B <i>two</i></select>', new RenderingContext(300, 200));
        $document = $session->getDocument();
        self::assertCount(2, $document->querySelectorAll('select'));
        self::assertNotNull($document->querySelector('#a option b'));
        self::assertSame('one', $document->querySelector('#a option b')->textContent);
        self::assertNotNull($document->querySelector('#b option i'));
        self::assertSame('two', $document->querySelector('#b option i')->textContent);
        $source = $document->saveHtml();
        $select = $document->getElementById('a');
        $option = $select->querySelector('option');
        $session->focus($select);
        $session->showPicker($select);
        self::assertSame($option, $document->querySelector('#a option'));
        self::assertSame('700', $session->render()->getComputedStyle($option->querySelector('b'))['font-weight']);
        self::assertSame($source, $document->saveHtml());
    }

    public function testRawTextCommentsAndAttributesAreUnchanged()
    {
        $html = '<!doctype html><title>Literal &lt;select&gt;</title><style>p::before { content: "<select>" }</style><script>const html = "<select></select>";</script><!-- <select> --><div title="quoted > <select>">x</div><textarea>&lt;select&gt;</textarea><select><option><b>x</b></option></select>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 200));
        $document = $session->getDocument();
        self::assertSame('Literal <select>', $document->title);
        self::assertSame('p::before { content: "<select>" }', $document->querySelector('style')->textContent);
        self::assertSame('const html = "<select></select>";', $document->querySelector('script')->textContent);
        self::assertSame('quoted > <select>', $document->querySelector('div')->getAttribute('title'));
        self::assertSame('<select>', $document->querySelector('textarea')->textContent);
        self::assertCount(1, $document->querySelectorAll('select'));
        self::assertNotNull($document->querySelector('select option b'));
        self::assertSame('x', $document->querySelector('select option b')->textContent);
        $comment = $document->querySelector('script')->nextSibling;
        self::assertInstanceOf(\Dom\Comment::class, $comment);
        self::assertSame(' <select> ', $comment->data);
    }

    public function testASelectInsideAShadowTreeKeepsItsRichOptionAndNativeIdentity()
    {
        $session = new HtmlRenderer()->createSession('<x-host><template shadowrootmode="open"><select id="s"><option><b>x</b></option></select></template></x-host>', new RenderingContext(300, 200));
        $document = $session->getDocument();
        $select = null;
        foreach ($session->getComposedElements() as [$element]) {
            if ('s' === $element->id) {
                $select = $element;
                break;
            }
        }
        self::assertInstanceOf(\Dom\HTMLElement::class, $select);
        self::assertSame('s', $select->id);
        self::assertNotNull($select->querySelector('option b'));
        self::assertSame('x', $select->querySelector('option b')->textContent);
        self::assertInstanceOf(\Dom\DocumentFragment::class, $select->parentNode);
        $source = $document->saveHtml();
        $session->focus($select);
        $session->showPicker($select);
        self::assertSame($select, $session->getFocusedElement());
        self::assertNotEmpty($session->render()->getBounds($select));
        self::assertSame($source, $document->saveHtml());
    }

    public function testTemporaryNamesDoNotChangeAuthoredElementsOrRepeatedParsing()
    {
        $html = '<html-renderer-select-0 id="own">Own</html-renderer-select-0><HTML-RENDERER-SELECT-1 id="upper">Upper</HTML-RENDERER-SELECT-1><select id="s" data-name="html-renderer-select-2"><option><b>Rich</b></option></select>';
        $renderer = new HtmlRenderer();
        $first = $renderer->createSession($html, new RenderingContext(300, 200));
        $second = $renderer->createSession($html, new RenderingContext(300, 200));
        self::assertSame($first->getDocument()->saveHtml(), $second->getDocument()->saveHtml());
        self::assertSame('html-renderer-select-0', $first->getDocument()->getElementById('own')->localName);
        self::assertSame('html-renderer-select-1', $first->getDocument()->getElementById('upper')->localName);
        self::assertSame('html-renderer-select-2', $first->getDocument()->getElementById('s')->getAttribute('data-name'));
        self::assertNotNull($first->getDocument()->querySelector('#s option b'));
        self::assertSame('Rich', $first->getDocument()->querySelector('#s option b')->textContent);
        self::assertNotSame($first->getDocument(), $second->getDocument());
    }

    public function testUnrelatedMutationsAndOwnedEditsKeepRichOptionIdentity()
    {
        $session = new HtmlRenderer()->createSession('<x-host><template shadowrootmode="open"><select id="s"><option><b>rich</b></option></select></template></x-host>', new RenderingContext(300, 200));
        $select = self::element($session, 's');
        $option = $select->querySelector('option');
        $bold = $option->querySelector('b');
        self::assertNotNull($bold);
        $template = $session->getDocument()->querySelector('template');
        $native = $template->innerHTML;
        $paragraph = $session->getDocument()->createElement('p');
        $paragraph->textContent = 'outside';
        $session->getDocument()->body->appendChild($paragraph);
        $session->render();
        self::assertSame($select, self::element($session, 's'));
        self::assertSame($option, $select->querySelector('option'));
        self::assertSame($bold, $option->querySelector('b'));
        $bold->textContent = 'changed';
        $session->focus($select);
        $session->showPicker($select);
        $result = $session->render();
        self::assertSame('changed', self::element($session, 's')->querySelector('b')->textContent);
        self::assertNotEmpty($result->getBounds($bold));
        self::assertSame($native, $template->innerHTML);
    }

    public function testChangedTemplateMarkupReplacesOwnedNodesAndClearsTheirFocus()
    {
        $session = new HtmlRenderer()->createSession('<x-host><template shadowrootmode="open"><select id="s"><option><b>rich</b></option></select></template></x-host>', new RenderingContext(300, 200));
        $select = self::element($session, 's');
        $reference = \WeakReference::create($select);
        $session->focus($select);
        $session->getDocument()->querySelector('template')->innerHTML = '<select id="s"><option>plain</option></select>';
        $session->render();
        $current = self::element($session, 's');
        self::assertNotSame($select, $current);
        self::assertSame('plain', $current->textContent);
        self::assertNull($current->querySelector('b'));
        self::assertNull($session->getFocusedElement());
        unset($select);
        while (gc_collect_cycles() > 0) {
        }
        self::assertNull($reference->get());
    }

    public function testRemovingAHostReleasesSourceTemplatesAndOwnedSelects()
    {
        $session = new HtmlRenderer()->createSession('<x-host><template shadowrootmode="open"><select id="s"><option><b>rich</b></option></select></template></x-host>', new RenderingContext(300, 200));
        $select = self::element($session, 's');
        $ownedReference = \WeakReference::create($select);
        $template = $session->getDocument()->querySelector('template');
        $sourceReference = \WeakReference::create($template);
        $template->parentElement->remove();
        unset($select, $template);
        $session->render();
        while (gc_collect_cycles() > 0) {
        }
        self::assertNull($ownedReference->get());
        self::assertNull($sourceReference->get());
    }

    public function testIdenticalNativeTemplateAssignmentKeepsTheExistingOwnedCache()
    {
        $session = new HtmlRenderer()->createSession('<x-host><template shadowrootmode="open"><select id="s"><option><b>rich</b></option></select></template></x-host>', new RenderingContext(300, 200));
        $select = self::element($session, 's');
        $bold = $select->querySelector('b');
        self::assertNotNull($bold);
        $template = $session->getDocument()->querySelector('template');
        $source = $session->getDocument()->saveHtml();
        $template->innerHTML = $template->innerHTML;
        $session->render();
        self::assertSame($select, self::element($session, 's'));
        self::assertSame($bold, $select->querySelector('b'));
        self::assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testMultipleAndNestedTemplatesKeepTheirOwnRichOptions()
    {
        $html = '<x-first><template shadowrootmode="open"><select id="plain"><option>plain</option></select><x-inner><template shadowrootmode="open"><select id="nested"><option><b>nested</b></option></select></template></x-inner></template></x-first><x-second><template shadowrootmode="open"><select id="second"><option><i>second</i></option></select></template></x-second>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 200));
        $nested = self::element($session, 'nested');
        $second = self::element($session, 'second');
        self::assertNotNull($nested->querySelector('b'));
        self::assertNotNull($second->querySelector('i'));
        self::assertSame('nested', $nested->querySelector('b')->textContent);
        self::assertSame('second', $second->querySelector('i')->textContent);
        self::assertSame('plain', self::element($session, 'plain')->textContent);
        self::assertStringNotContainsString('html-renderer-select-', $session->getDocument()->saveHtml());
        $session->getDocument()->body->appendChild($session->getDocument()->createElement('hr'));
        $session->render();
        self::assertSame($nested, self::element($session, 'nested'));
        self::assertSame($second, self::element($session, 'second'));
    }

    public function testEntityDecodedTagNamesAndForeignNamespacesStayUnchanged()
    {
        $html = '<x-host><template shadowrootmode="open"><select id="s" data-name="&lt;html&#45;renderer&#45;select&#45;0&gt;"><option><b>rich</b></option></select><div id="literal" title="&lt;html&#45;renderer&#45;select&#45;0&gt;">literal</div></template></x-host><svg><select id="foreign" data-name="kept" xml:lang="fr"/></svg>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 200));
        self::assertSame('<html-renderer-select-0>', self::element($session, 's')->getAttribute('data-name'));
        self::assertSame('<html-renderer-select-0>', self::element($session, 'literal')->getAttribute('title'));
        $foreign = $session->getDocument()->getElementById('foreign');
        self::assertNotNull($foreign);
        self::assertSame('http://www.w3.org/2000/svg', $foreign->namespaceURI);
        self::assertSame('select', $foreign->localName);
        self::assertSame('kept', $foreign->getAttribute('data-name'));
        $native = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR)->querySelector('[id="foreign"]');
        self::assertSame($native->getAttributeNS('http://www.w3.org/XML/1998/namespace', 'lang'), $foreign->getAttributeNS('http://www.w3.org/XML/1998/namespace', 'lang'));
    }

    #[DataProvider('nativeScenes')]
    public function testOriginalMarkupMatchesChrome(array $scene, array $reference)
    {
        [$width, $height, $dpr] = $reference['viewport'];
        $session = new HtmlRenderer()->createSession($scene['html'], new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $selects = [];
        foreach ($session->getComposedElements() as [$element]) {
            if ('select' !== $element->localName || 'http://www.w3.org/1999/xhtml' !== $element->namespaceURI) {
                continue;
            }
            $options = [];
            foreach ($element->querySelectorAll('option') as $option) {
                $options[] = ['text' => $option->textContent, 'html' => $option->innerHTML, 'bold' => $option->querySelector('b')?->textContent, 'italic' => $option->querySelector('i')?->textContent];
            }
            $selects[] = ['id' => $element->getAttribute('id') ?? '', 'options' => $options];
        }
        $actual = [
            'selects' => $selects,
            'title' => $document->title,
            'style' => $document->querySelector('style')?->textContent,
            'script' => $document->querySelector('script')?->textContent,
            'attribute' => $document->querySelector('div')?->getAttribute('title'),
            'textarea' => $document->querySelector('textarea')?->textContent,
            'shadow' => null !== $document->querySelector('x-host') && null !== $document->querySelector('template[shadowrootmode="open"]'),
        ];
        foreach ($actual as $key => $value) {
            self::assertSame($reference[$key], $value, $key);
        }
        self::assertSame($source, $document->saveHtml());
    }

    public static function nativeScenes(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/SelectMarkupNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        $scenes = array_column($data['scenes'], null, 'name');
        foreach ($data['records'] as $index => $record) {
            yield $record['name'].' '.$index => [$scenes[$record['name']], $record];
        }
    }

    public function testPlaintextKeepsApparentEndTagsAndSelectTagsAsText()
    {
        $html = '<select><option><b>rich</b></option></select><plaintext>one</plaintext><select><option>literal</option></select>';
        $native = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 200));
        self::assertSame($native->querySelector('plaintext')->textContent, $session->getDocument()->querySelector('plaintext')->textContent);
        self::assertNotNull($session->getDocument()->querySelector('select option b'));
    }

    public function testForeignCdataKeepsLiteralSelectTags()
    {
        $html = '<svg><text><![CDATA[<select>]]></text></svg><select><option><b>rich</b></option></select>';
        $native = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 200));
        self::assertSame($native->querySelector('text')->textContent, $session->getDocument()->querySelector('text')->textContent);
        self::assertNotNull($session->getDocument()->querySelector('select option b'));
    }

    public function testDoctypeIdentifiersKeepLiteralSelectTags()
    {
        $html = '<!DOCTYPE html PUBLIC "literal <select>" "other <select>"><select><option><b>rich</b></option></select>';
        $native = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 200));
        self::assertSame($native->doctype->publicId, $session->getDocument()->doctype->publicId);
        self::assertSame($native->doctype->systemId, $session->getDocument()->doctype->systemId);
    }

    private static function element(RenderSession $session, string $id): \Dom\Element
    {
        foreach ($session->getComposedElements() as [$element]) {
            if ($id === $element->id) {
                return $element;
            }
        }
        self::fail('Missing composed element: '.$id);
    }
}
