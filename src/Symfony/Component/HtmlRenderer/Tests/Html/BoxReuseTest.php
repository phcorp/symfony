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
use Symfony\Component\HtmlRenderer\Content\ContentLayout;
use Symfony\Component\HtmlRenderer\Content\IntrinsicSize;
use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Html\BoxBuilder;
use Symfony\Component\HtmlRenderer\Html\BoxReuse;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

class BoxReuseTest extends TestCase
{
    public function testUnchangedBlocksKeepTheirBoxes()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>.changed{color:red}</style><p id="changed">Changed <em>text</em></p><p id="kept">Kept <em>text</em></p>');
        $builder = new BoxReuseBuilder();
        $first = $builder->build($document);
        $document->getElementById('changed')->setAttribute('class', 'changed');
        $second = $builder->build($document);

        $this->assertSame(self::find($first, 'kept'), self::find($second, 'kept'));
        $this->assertNotSame(self::find($first, 'changed'), self::find($second, 'changed'));
    }

    public function testBlocksWhoseCommentsChangeAreBuiltAgain()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p id="changed">Changed<!-- before --></p><p id="kept">Kept</p>');
        $builder = new BoxReuseBuilder();
        $first = $builder->build($document);
        $document->getElementById('changed')->lastChild->data = ' after ';
        $second = $builder->build($document);

        $this->assertSame(self::find($first, 'kept'), self::find($second, 'kept'));
        $this->assertNotSame(self::find($first, 'changed'), self::find($second, 'changed'));
    }

    public function testBlocksWhoseAttributesMoveToAnotherNamespaceAreBuiltAgain()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p id="changed">Changed</p><p id="kept">Kept</p>');
        $changed = $document->getElementById('changed');
        $changed->setAttributeNS('urn:first', 'x:data', 'value');
        $builder = new BoxReuseBuilder();
        $first = $builder->build($document);
        $changed->removeAttributeNS('urn:first', 'data');
        $changed->setAttributeNS('urn:second', 'x:data', 'value');
        $second = $builder->build($document);

        $this->assertSame(self::find($first, 'kept'), self::find($second, 'kept'));
        $this->assertNotSame(self::find($first, 'changed'), self::find($second, 'changed'));
    }

    public function testBlocksKeptInsideAReusedBlockStayKept()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>.changed{color:red}</style><div><p id="changed">Changed</p><p id="kept">Kept</p></div>');
        $builder = new BoxReuseBuilder();
        $first = $builder->build($document);
        $builder->build($document);
        $document->getElementById('changed')->setAttribute('class', 'changed');

        $this->assertSame(self::find($first, 'kept'), self::find($builder->build($document), 'kept'));
    }

    public function testScrollingKeepsTheBoxesOfTheScrolledBlocks()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="scroller" style="overflow:auto;height:40px"><p id="kept">Kept</p></div>');
        $builder = new BoxReuseBuilder();
        $states = new \SplObjectStorage();
        $states[$document->getElementById('scroller')] = ['scroll-y' => 1.0];
        $first = $builder->build($document, $states);
        $states[$document->getElementById('scroller')] = ['scroll-y' => 5.0];

        $this->assertSame(self::find($first, 'kept'), self::find($builder->build($document, $states), 'kept'));
    }

    public function testReplacedContentIsResolvedOncePerElementAndBuild()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div><div><div id="target"><p>text</p><x-chart></x-chart></div></div></div>');
        $calls = 0;
        $resolver = static function (\Dom\Element $element) use (&$calls): ?ReplacedContentInterface {
            if ('x-chart' !== $element->localName) {
                return null;
            }
            ++$calls;

            return new BoxReuseReplacedContent();
        };
        $builder = new BoxReuseBuilder();
        foreach ([1, 2, 3] as $build) {
            $builder->build($document, null, $resolver);
            $this->assertSame($build, $calls);
        }
    }

    public function testAnOuterBlockBuiltAgainDoesNotResolveTheElementsInsideItTwice()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>.on + div .letter::first-letter{color:red}</style><p id="before">before</p><div><div class="letter"><p>text <em>inside</em></p></div></div>');
        $calls = [];
        $resolver = static function (\Dom\Element $element) use (&$calls): null {
            $calls[spl_object_id($element)] = ($calls[spl_object_id($element)] ?? 0) + 1;

            return null;
        };
        $builder = new BoxReuseBuilder();
        $builder->build($document, null, $resolver);
        $document->getElementById('before')->setAttribute('class', 'on');
        $calls = [];
        $builder->build($document, null, $resolver);

        $this->assertSame([1], array_values(array_unique($calls)));
    }

    public function testBlocksAnchoredByStateAreNotKept()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><button id="invoker">open</button><div id="target"><p id="anchored">text</p></div>');
        $states = new \SplObjectStorage();
        $states[$document->getElementById('anchored')] = ['anchor' => $document->getElementById('invoker')];
        $builder = new BoxReuseBuilder();
        $builder->build($document, $states);
        $document->getElementById('invoker')->remove();
        $after = $builder->build($document, $states);

        $this->assertNull(self::find($after, 'anchored')->anchor);
    }

    public function testBlocksTooLargeToKeepDoNotUseUpTheBudgetOfTheBlocksAfterThem()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html>'.str_repeat('<div>', 120).str_repeat('<p a="1" b="2" c="3" d="4" e="5" f="6">text</p>', 800).str_repeat('</div>', 120).'<div id="kept"><p>kept</p></div>');
        $builder = new BoxReuseBuilder();

        $this->assertSame(self::find($builder->build($document), 'kept'), self::find($builder->build($document), 'kept'));
    }

    #[DataProvider('provideChanges')]
    public function testBlocksAreBuiltAgainWhenWhatTheyWereBuiltFromChanges(string $html, \Closure $change)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html>'.$html);
        $builder = new BoxReuseBuilder();
        $before = $builder->build($document);
        $change($document);
        $after = $builder->build($document);

        $this->assertNotSame(self::find($before, 'target'), self::find($after, 'target'));
        $this->assertSame(self::shape(self::find((new BoxReuseBuilder())->build($document), 'target')), self::shape(self::find($after, 'target')));
    }

    public static function provideChanges(): iterable
    {
        yield 'text of a descendant' => ['<div id="target"><p><em id="em">old</em></p></div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('em')->firstChild->data = 'new'];
        yield 'attribute of a descendant' => ['<style>[lang=fr]{font-style:italic}</style><div id="target"><p><span id="span">text</span></p></div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('span')->setAttribute('lang', 'fr')];
        yield 'inserted descendant' => ['<div id="target"><p id="p">text</p></div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('p')->after($document->createElement('p'))];
        yield 'style from a sibling selector' => ['<style>.on + div{letter-spacing:2px}</style><p id="before">before</p><div id="target"><p>text</p></div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('before')->setAttribute('class', 'on')];
        yield 'first letter from a sibling selector' => ['<style>.on + div::first-letter{color:red}</style><p id="before">before</p><div id="target">text</div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('before')->setAttribute('class', 'on')];
        yield 'decoration of an ancestor' => ['<style>.on{text-decoration:underline}</style><section id="section"><div id="target"><p>text</p></div></section>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('section')->setAttribute('class', 'on')];
        yield 'inherited style' => ['<style>.on{text-transform:uppercase}</style><section id="section"><div id="target"><p>text</p></div></section>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('section')->setAttribute('class', 'on')];
    }

    #[DataProvider('provideDependentBlocks')]
    public function testBlocksThatDependOnTheRestOfTheDocumentAreNotKept(string $html)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html>'.$html);
        $builder = new BoxReuseBuilder();

        $this->assertNotSame(self::find($builder->build($document), 'target'), self::find($builder->build($document), 'target'));
    }

    public static function provideDependentBlocks(): iterable
    {
        yield 'list items' => ['<div id="target"><ol><li>item</li></ol></div>'];
        yield 'counter increments' => ['<style>h2{counter-increment:section}</style><div id="target"><h2>title</h2></div>'];
        yield 'generated content' => ['<style>p::before{content:counter(section)}</style><div id="target"><p>text</p></div>'];
        yield 'generated content past its limits' => ['<style>body{counter-reset:c}p::before{counter-increment:c;content:'.str_repeat('url(a.png) ', 300).'}</style><div id="target"><p>text</p></div>'];
        yield 'form controls' => ['<div id="target"><input value="text"></div>'];
        yield 'positioned descendants' => ['<div id="target"><p style="position:absolute">text</p></div>'];
    }

    public function testASessionDrawsBlocksKeptAcrossFramesLikeAFreshRender()
    {
        $html = '<!doctype html><style>.on + div::first-letter{color:red}.on + div p{letter-spacing:2px}</style><p id="before">before</p><div><p>First paragraph</p><p>Second <a href="#">link</a></p></div><p>After</p>';
        $context = new RenderingContext(200, 300, null, null, null, null, [], null, [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession($html, $context);
        $session->render();
        $session->getDocument()->getElementById('before')->setAttribute('class', 'on');
        $session->invalidate();

        $this->assertSame((new HtmlRenderer())->render($session->getDocument()->saveHtml(), $context)->getDisplayList()->getOperations(), $session->render()->getDisplayList()->getOperations());
    }

    /**
     * The blocks of the content of a flex or grid <details> are built in a block, its summary as one of its items: a frame
     * that keeps them, or builds them again when the display of the <details> changes, draws them as a fresh render does.
     */
    #[DataProvider('provideDetailsDisplayChanges')]
    public function testASessionDrawsTheContentOfAFlexOrGridDetailsLikeAFreshRender(string $from, string $to)
    {
        $html = '<!doctype html><style>.on + details{display:'.$to.'}</style><p id="before">before</p><details open style="display:'.$from.'"><summary style="display:inline;width:120px">S</summary><div><p>First</p></div> text <span style="width:50px">span</span><div>last</div></details>';
        $context = new RenderingContext(200, 300, null, null, null, null, [], null, [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession($html, $context);
        $session->render();
        $session->getDocument()->getElementById('before')->setAttribute('class', 'on');
        $session->invalidate();

        $this->assertSame((new HtmlRenderer())->render($session->getDocument()->saveHtml(), $context)->getDisplayList()->getOperations(), $session->render()->getDisplayList()->getOperations());
    }

    public static function provideDetailsDisplayChanges(): iterable
    {
        yield 'flex kept' => ['flex', 'flex'];
        yield 'block to flex' => ['block', 'flex'];
        yield 'flex to grid' => ['flex', 'grid'];
        yield 'grid to block' => ['grid', 'block'];
    }

    /**
     * These cascade reads bypass the recorded reads: the blocks holding them are never kept.
     */
    #[DataProvider('provideUnrecordedReads')]
    public function testASessionDrawsBlocksWithUnrecordedReadsLikeAFreshRender(string $html, ?string $userAgentStylesheet = null)
    {
        $context = new RenderingContext(200, 300, null, null, null, null, [], $userAgentStylesheet, [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession('<!doctype html>'.$html.'<p>After</p>', $context);
        $before = $session->render()->getDisplayList()->getOperations();
        $session->getDocument()->getElementById('before')->setAttribute('class', 'on');
        $session->invalidate();
        $after = $session->render()->getDisplayList()->getOperations();

        $this->assertNotSame($before, $after);
        $this->assertSame((new HtmlRenderer())->render($session->getDocument()->saveHtml(), $context)->getDisplayList()->getOperations(), $after);
    }

    public static function provideUnrecordedReads(): iterable
    {
        yield 'checkmark content' => ['<style>.on + div option::checkmark{content:"*"}</style><p id="before">before</p><div><select size="2"><option selected>A</option><option>B</option></select></div>'];
        yield 'checkmark visibility' => ['<style>option::checkmark{content:"*"}.on + div option::checkmark{visibility:visible}</style><p id="before">before</p><div><select size="2"><option selected>A</option><option>B</option></select></div>'];
        yield 'password chrome' => ['<style>.on + div input::after{content:"!"}</style><p id="before">before</p><div><input type="password" value="secret"></div>', 'input[type=password]::after{content:"*"}'];
        yield 'first line under a specified color' => ['<style>body{color:black}div::first-line{color:red}.on + div span{color:black}</style><p id="before">before</p><div>text <span>span</span></div>'];
    }

    private static function find(Box $box, string $id): ?Box
    {
        if ($box->node instanceof \Dom\Element && $id === $box->node->getAttribute('id') && null === $box->pseudoElement) {
            return $box;
        }
        foreach ($box->children as $child) {
            if (null !== $found = self::find($child, $id)) {
                return $found;
            }
        }

        return null;
    }

    private static function shape(Box $box): array
    {
        return [$box->node?->nodeName, $box->display, $box->style, $box->text, $box->pseudoElement, \array_map(self::shape(...), $box->children)];
    }
}

class BoxReuseBuilder
{
    private BoxReuse $reuse;

    public function __construct()
    {
        $this->reuse = new BoxReuse();
    }

    public function build(\Dom\HTMLDocument $document, ?\SplObjectStorage $states = null, ?\Closure $replacedContent = null): Box
    {
        $resources = new ResourceCollection(new ResourceLoader());
        $resolver = new StyleResolver($resources);
        $builder = new BoxBuilder($resolver->resolve($document, 200, 300), $resolver, $resources, $states ?? new \SplObjectStorage(), $replacedContent);
        $builder->reuseBoxes($this->reuse);
        $this->reuse->begin([$document]);
        try {
            return $builder->build($document->documentElement);
        } finally {
            $this->reuse->end();
        }
    }
}

class BoxReuseReplacedContent implements ReplacedContentInterface
{
    public function getIntrinsicSize(): IntrinsicSize
    {
        return new IntrinsicSize(10.0, 10.0, 10.0);
    }

    public function layout(float $width, float $availableHeight): ContentLayout
    {
        return new ContentLayout(10.0, new DisplayList([]));
    }
}
