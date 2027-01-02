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
        $this->assertCount(2, $document->querySelectorAll('select'));
        $this->assertNotNull($document->querySelector('#a option b'));
        $this->assertSame('one', $document->querySelector('#a option b')->textContent);
        $this->assertNotNull($document->querySelector('#b option i'));
        $this->assertSame('two', $document->querySelector('#b option i')->textContent);
        $source = $document->saveHtml();
        $select = $document->getElementById('a');
        $option = $select->querySelector('option');
        $session->focus($select);
        $session->showPicker($select);
        $this->assertSame($option, $document->querySelector('#a option'));
        $this->assertSame('700', $session->render()->getComputedStyle($option->querySelector('b'))['font-weight']);
        $this->assertSame($source, $document->saveHtml());
    }

    public function testRawTextCommentsAndAttributesAreUnchanged()
    {
        $html = '<!doctype html><title>Literal &lt;select&gt;</title><style>p::before { content: "<select>" }</style><script>const html = "<select></select>";</script><!-- <select> --><div title="quoted > <select>">x</div><textarea>&lt;select&gt;</textarea><select><option><b>x</b></option></select>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 200));
        $document = $session->getDocument();
        $this->assertSame('Literal <select>', $document->title);
        $this->assertSame('p::before { content: "<select>" }', $document->querySelector('style')->textContent);
        $this->assertSame('const html = "<select></select>";', $document->querySelector('script')->textContent);
        $this->assertSame('quoted > <select>', $document->querySelector('div')->getAttribute('title'));
        $this->assertSame('<select>', $document->querySelector('textarea')->textContent);
        $this->assertCount(1, $document->querySelectorAll('select'));
        $this->assertNotNull($document->querySelector('select option b'));
        $this->assertSame('x', $document->querySelector('select option b')->textContent);
        $comment = $document->querySelector('script')->nextSibling;
        $this->assertInstanceOf(\Dom\Comment::class, $comment);
        $this->assertSame(' <select> ', $comment->data);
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
        $this->assertInstanceOf(\Dom\HTMLElement::class, $select);
        $this->assertSame('s', $select->id);
        $this->assertNotNull($select->querySelector('option b'));
        $this->assertSame('x', $select->querySelector('option b')->textContent);
        $this->assertInstanceOf(\Dom\DocumentFragment::class, $select->parentNode);
        $source = $document->saveHtml();
        $session->focus($select);
        $session->showPicker($select);
        $this->assertSame($select, $session->getFocusedElement());
        $this->assertNotEmpty($session->render()->getBounds($select));
        $this->assertSame($source, $document->saveHtml());
    }

    public function testTemporaryNamesDoNotChangeAuthoredElementsOrRepeatedParsing()
    {
        $html = '<html-renderer-select-0 id="own">Own</html-renderer-select-0><HTML-RENDERER-SELECT-1 id="upper">Upper</HTML-RENDERER-SELECT-1><select id="s" data-name="html-renderer-select-2"><option><b>Rich</b></option></select>';
        $renderer = new HtmlRenderer();
        $first = $renderer->createSession($html, new RenderingContext(300, 200));
        $second = $renderer->createSession($html, new RenderingContext(300, 200));
        $this->assertSame($first->getDocument()->saveHtml(), $second->getDocument()->saveHtml());
        $this->assertSame('html-renderer-select-0', $first->getDocument()->getElementById('own')->localName);
        $this->assertSame('html-renderer-select-1', $first->getDocument()->getElementById('upper')->localName);
        $this->assertSame('html-renderer-select-2', $first->getDocument()->getElementById('s')->getAttribute('data-name'));
        $this->assertNotNull($first->getDocument()->querySelector('#s option b'));
        $this->assertSame('Rich', $first->getDocument()->querySelector('#s option b')->textContent);
        $this->assertNotSame($first->getDocument(), $second->getDocument());
    }

    public function testUnrelatedMutationsAndOwnedEditsKeepRichOptionIdentity()
    {
        $session = new HtmlRenderer()->createSession('<x-host><template shadowrootmode="open"><select id="s"><option><b>rich</b></option></select></template></x-host>', new RenderingContext(300, 200));
        $select = self::element($session, 's');
        $option = $select->querySelector('option');
        $bold = $option->querySelector('b');
        $this->assertNotNull($bold);
        $template = $session->getDocument()->querySelector('template');
        $native = $template->innerHTML;
        $paragraph = $session->getDocument()->createElement('p');
        $paragraph->textContent = 'outside';
        $session->getDocument()->body->appendChild($paragraph);
        $session->render();
        $this->assertSame($select, self::element($session, 's'));
        $this->assertSame($option, $select->querySelector('option'));
        $this->assertSame($bold, $option->querySelector('b'));
        $bold->textContent = 'changed';
        $session->focus($select);
        $session->showPicker($select);
        $result = $session->render();
        $this->assertSame('changed', self::element($session, 's')->querySelector('b')->textContent);
        $this->assertNotEmpty($result->getBounds($bold));
        $this->assertSame($native, $template->innerHTML);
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
        $this->assertNotSame($select, $current);
        $this->assertSame('plain', $current->textContent);
        $this->assertNull($current->querySelector('b'));
        $this->assertNull($session->getFocusedElement());
        unset($select);
        while (gc_collect_cycles() > 0) {
        }
        $this->assertNull($reference->get());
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
        $this->assertNull($ownedReference->get());
        $this->assertNull($sourceReference->get());
    }

    public function testIdenticalNativeTemplateAssignmentKeepsTheExistingOwnedCache()
    {
        $session = new HtmlRenderer()->createSession('<x-host><template shadowrootmode="open"><select id="s"><option><b>rich</b></option></select></template></x-host>', new RenderingContext(300, 200));
        $select = self::element($session, 's');
        $bold = $select->querySelector('b');
        $this->assertNotNull($bold);
        $template = $session->getDocument()->querySelector('template');
        $source = $session->getDocument()->saveHtml();
        $template->innerHTML = $template->innerHTML;
        $session->render();
        $this->assertSame($select, self::element($session, 's'));
        $this->assertSame($bold, $select->querySelector('b'));
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testMultipleAndNestedTemplatesKeepTheirOwnRichOptions()
    {
        $html = '<x-first><template shadowrootmode="open"><select id="plain"><option>plain</option></select><x-inner><template shadowrootmode="open"><select id="nested"><option><b>nested</b></option></select></template></x-inner></template></x-first><x-second><template shadowrootmode="open"><select id="second"><option><i>second</i></option></select></template></x-second>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 200));
        $nested = self::element($session, 'nested');
        $second = self::element($session, 'second');
        $this->assertNotNull($nested->querySelector('b'));
        $this->assertNotNull($second->querySelector('i'));
        $this->assertSame('nested', $nested->querySelector('b')->textContent);
        $this->assertSame('second', $second->querySelector('i')->textContent);
        $this->assertSame('plain', self::element($session, 'plain')->textContent);
        $this->assertStringNotContainsString('html-renderer-select-', $session->getDocument()->saveHtml());
        $session->getDocument()->body->appendChild($session->getDocument()->createElement('hr'));
        $session->render();
        $this->assertSame($nested, self::element($session, 'nested'));
        $this->assertSame($second, self::element($session, 'second'));
    }

    public function testEntityDecodedTagNamesAndForeignNamespacesStayUnchanged()
    {
        $html = '<x-host><template shadowrootmode="open"><select id="s" data-name="&lt;html&#45;renderer&#45;select&#45;0&gt;"><option><b>rich</b></option></select><div id="literal" title="&lt;html&#45;renderer&#45;select&#45;0&gt;">literal</div></template></x-host><svg><select id="foreign" data-name="kept" xml:lang="fr"/></svg>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 200));
        $this->assertSame('<html-renderer-select-0>', self::element($session, 's')->getAttribute('data-name'));
        $this->assertSame('<html-renderer-select-0>', self::element($session, 'literal')->getAttribute('title'));
        $foreign = $session->getDocument()->getElementById('foreign');
        $this->assertNotNull($foreign);
        $this->assertSame('http://www.w3.org/2000/svg', $foreign->namespaceURI);
        $this->assertSame('select', $foreign->localName);
        $this->assertSame('kept', $foreign->getAttribute('data-name'));
        $native = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR)->querySelector('[id="foreign"]');
        $this->assertSame($native->getAttributeNS('http://www.w3.org/XML/1998/namespace', 'lang'), $foreign->getAttributeNS('http://www.w3.org/XML/1998/namespace', 'lang'));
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
            $this->assertSame($reference[$key], $value, $key);
        }
        $this->assertSame($source, $document->saveHtml());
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
        $this->assertSame($native->querySelector('plaintext')->textContent, $session->getDocument()->querySelector('plaintext')->textContent);
        $this->assertNotNull($session->getDocument()->querySelector('select option b'));
    }

    public function testForeignCdataKeepsLiteralSelectTags()
    {
        $html = '<svg><text><![CDATA[<select>]]></text></svg><select><option><b>rich</b></option></select>';
        $native = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 200));
        $this->assertSame($native->querySelector('text')->textContent, $session->getDocument()->querySelector('text')->textContent);
        $this->assertNotNull($session->getDocument()->querySelector('select option b'));
    }

    public function testDoctypeIdentifiersKeepLiteralSelectTags()
    {
        $html = '<!DOCTYPE html PUBLIC "literal <select>" "other <select>"><select><option><b>rich</b></option></select>';
        $native = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 200));
        $this->assertSame($native->doctype->publicId, $session->getDocument()->doctype->publicId);
        $this->assertSame($native->doctype->systemId, $session->getDocument()->doctype->systemId);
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
