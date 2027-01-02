<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Content\ContentLayout;
use Symfony\Component\HtmlRenderer\Content\IntrinsicSize;
use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class PlaintextDirectionTest extends TestCase
{
    public function testWrappedParagraphKeepsItsFirstStrongDirection()
    {
        $result = $this->render('aaa bbb ccc ddd eee fff ggg hhh');
        $ops = $this->texts($result->getDisplayList()->getOperations());
        $this->assertSame(0.0, $ops[array_key_last($ops)]['x']);
        $this->assertSame('rtl', $result->getComputedStyle($result->getDocument()->querySelector('p'))['direction']);
    }

    public function testNeutralParagraphDefaultsToLeftToRight()
    {
        $ops = $this->texts($this->render('...')->getDisplayList()->getOperations());
        $this->assertSame(0.0, $ops[0]['x']);
    }

    public function testForcedBreakStartsANewParagraph()
    {
        $ops = $this->texts($this->render('aaa bbb<br>אבג דהו')->getDisplayList()->getOperations());
        $this->assertSame(0.0, $ops[0]['x']);
        $this->assertSame(160.0, $ops[array_key_last($ops)]['x'] + $ops[array_key_last($ops)]['width']);
    }

    public function testIsolateDoesNotChooseTheOuterParagraphDirection()
    {
        $ops = $this->texts($this->render('<bdi>אבג</bdi> aaa bbb')->getDisplayList()->getOperations());
        $this->assertSame(0.0, min(array_column($ops, 'x')));
    }

    public function testDirectTextResetsAtPreservedBreaks()
    {
        $box = new Box(null, 'block', ['width' => '160px', 'font-size' => '16px', 'line-height' => '16px', 'direction' => 'rtl', 'unicode-bidi' => 'plaintext', 'white-space' => 'pre-line'], [], "aaa\nאבג\n...");
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 160, 160);
        $ops = $this->texts((new Painter())->paint($fragment)->getOperations());
        $this->assertSame([0.0, 136.0, 0.0], array_column($ops, 'x'));
        $this->assertSame('rtl', $fragment->style['direction']);
    }

    public function testPreservedParagraphsUseTheirOwnBaseDirection()
    {
        foreach (['pre', 'pre-line', 'pre-wrap', 'break-spaces'] as $whiteSpace) {
            $ops = $this->texts($this->render("aaa\nאבג", 'white-space:'.$whiteSpace)->getDisplayList()->getOperations());
            $this->assertSame([0.0, 136.0], array_column($ops, 'x'), $whiteSpace);
            $this->assertSame(['ltr', 'rtl'], array_column($ops, 'direction'), $whiteSpace);
        }
    }

    public function testAtomicContentsAndIsolatedGeneratedContentDoNotChooseTheBase()
    {
        foreach (['<span style="display:inline-block">אבג</span> aaa', '<span style="unicode-bidi:isolate">אבג</span> aaa', '<span style="unicode-bidi:isolate-override">אבג</span> aaa'] as $content) {
            $ops = $this->texts($this->render($content)->getDisplayList()->getOperations());
            $this->assertSame(0.0, min(array_column($ops, 'x')));
        }
        $ops = $this->texts($this->render('abc', '', 'p::before{content:"א";unicode-bidi:isolate}')->getDisplayList()->getOperations());
        $this->assertSame(0.0, min(array_column($ops, 'x')));
    }

    public function testGeneratedAfterContentParticipatesInTheParagraph()
    {
        $ops = $this->texts($this->render('...', 'direction:ltr', 'p::after{content:"א"}')->getDisplayList()->getOperations());
        $this->assertSame(128.0, $ops[0]['x']);
        $this->assertSame('rtl', $ops[0]['direction']);
        $this->assertSame(160.0, $ops[1]['x'] + $ops[1]['width']);
    }

    public function testMarkerIsolationCanBeOverriddenWithoutChangingTheComputedDirection()
    {
        // Not isolated, the marker gives the paragraph its direction, and goes right of the text like Chrome draws it
        foreach (['' => 8.0, 'isolate' => 8.0, 'normal' => 128.0] as $bidi => $expected) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,li{margin:0;font:16px/16px monospace}li{width:160px;direction:rtl;unicode-bidi:plaintext;list-style-position:inside}li::marker{content:"א"'.('' === $bidi ? '' : ';unicode-bidi:'.$bidi).'}</style><li>abc</li>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 200));
            $ops = array_column($this->texts($result->getDisplayList()->getOperations()), null, 'text');
            $this->assertSame($expected, $ops['abc']['x']);
            $this->assertSame('rtl', $result->getComputedStyle($document->querySelector('li'))['direction']);
        }
    }

    public function testPhysicalAlignmentAndLogicalBoxEdgesKeepTheirCssMeaning()
    {
        $result = $this->render('abc', 'text-align:right;margin-inline-start:16px');
        $ops = $this->texts($result->getDisplayList()->getOperations());
        $this->assertSame(136.0, $ops[0]['x']);
        $this->assertSame('ltr', $ops[0]['direction']);
        $style = $result->getComputedStyle($result->getDocument()->querySelector('p'));
        $this->assertSame('rtl', $style['direction']);
        $this->assertSame('16px', $style['margin-inline-start']);
    }

    public function testSourceIdentityAndCachedSessionRecomputeArePreserved()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;font:16px/16px monospace}p{width:160px;direction:rtl;unicode-bidi:plaintext}</style><p>aaa</p>');
        $text = $document->querySelector('p')->firstChild;
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(200, 200));
        $first = $session->render();
        $this->assertSame(0.0, $this->texts($first->getDisplayList()->getOperations())[0]['x']);
        $text->textContent = 'אבג';
        $second = $session->render();
        $this->assertSame(136.0, $this->texts($second->getDisplayList()->getOperations())[0]['x']);
        $this->assertSame($text, $document->querySelector('p')->firstChild);
        $this->assertSame('אבג', $text->textContent);
    }

    public function testIntrinsicSizingUsesTheSameParagraphDirectionAsPainting()
    {
        $measurer = new class implements TextMeasurerInterface {
            public float $advance = 8.0;

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return new TextMetrics(mb_strlen($text) * ('rtl' === $font->direction ? 2 * $this->advance : $this->advance), 12, 4);
            }
        };
        foreach (['width:80px', 'display:inline-block'] as $size) {
            $measurer->advance = 8.0;
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;font:16px/16px monospace}p{'.$size.';direction:rtl;unicode-bidi:plaintext}</style><p><span>aaa</span> bbb</p>');
            $session = (new HtmlRenderer())->createSession($document, new RenderingContext(200, 200, $measurer));
            $result = $session->render();
            $ops = $this->texts($result->getDisplayList()->getOperations());
            $this->assertSame([0.0, 0.0, 0.0], array_column($ops, 'y'));
            $this->assertSame([24.0, 8.0, 24.0], array_column($ops, 'width'));
            if ('display:inline-block' === $size) {
                $this->assertSame(56.0, $result->getBounds($document->querySelector('p'))[0]->width);
            }
            $measurer->advance = 4.0;
            $document->querySelector('span')->firstChild->textContent = 'ccc';
            $updated = $session->render();
            $updatedOps = $this->texts($updated->getDisplayList()->getOperations());
            $this->assertSame([12.0, 4.0, 12.0], array_column($updatedOps, 'width'));
            $this->assertSame([0.0, 0.0, 0.0], array_column($updatedOps, 'y'));
        }
    }

    public function testTextPositionUsesTheEffectiveParagraphDirection()
    {
        $result = $this->render('<span id="text">abc</span>', 'text-shadow:0 0 transparent');
        $element = $result->getDocument()->querySelector('#text');
        $this->assertSame(0, $result->getTextPosition($element, 0, 8));
        $this->assertSame(3, $result->getTextPosition($element, 24, 8));
        $this->assertSame('rtl', $result->getComputedStyle($element)['direction']);
        $this->assertSame('abc', $element->textContent);
    }

    public function testPreservedBreakBudgetIsReservedBeforeFragmentAllocation()
    {
        $source = str_repeat("a\n", 100001);
        $box = new Box(null, 'block', ['width' => '160px', 'font-size' => '16px', 'line-height' => '16px', 'unicode-bidi' => 'plaintext'], [new Box(null, 'inline', ['white-space' => 'pre-line'], [], $source)]);
        $this->expectException(\LengthException::class);
        $this->expectExceptionMessage('Preserved text exceeds the inline fragment limit.');
        (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 160, 160);
    }

    public function testOpaqueProvidersDoNotExposeTheirSourceChildrenToParagraphDirection()
    {
        $provider = new class implements ReplacedContentInterface {
            public int $layouts = 0;

            public function getIntrinsicSize(): IntrinsicSize
            {
                return new IntrinsicSize(24, 24, 16);
            }

            public function layout(float $width, float $height): ContentLayout
            {
                ++$this->layouts;

                return new ContentLayout(16, new DisplayList([]));
            }
        };
        $atomic = new Box(null, 'inline', [], [new Box(null, 'inline', [], [], 'אבג')], null, null, null, null, null, null, null, $provider);
        $box = new Box(null, 'block', ['width' => '160px', 'font-size' => '16px', 'line-height' => '16px', 'direction' => 'rtl', 'unicode-bidi' => 'plaintext'], [$atomic, new Box(null, 'inline', [], [], 'abc')]);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 160, 160);
        $ops = $this->texts((new Painter())->paint($fragment)->getOperations());
        $this->assertSame('abc', $ops[0]['text']);
        $this->assertSame('ltr', $ops[0]['direction']);
        $this->assertSame(24.0, $ops[0]['x']);
        $this->assertSame(1, $provider->layouts);
    }

    public function testFloatContentsDoNotChooseTheParagraphDirection()
    {
        $ops = $this->texts($this->render('<span style="float:left;width:32px;height:32px">אבג</span>abc')->getDisplayList()->getOperations());
        $this->assertSame('abc', $ops[1]['text']);
        $this->assertSame(32.0, $ops[1]['x']);
        $this->assertSame('ltr', $ops[1]['direction']);
    }

    public function testNowrapMinimumWidthUsesTheDirectTextParagraphDirection()
    {
        $measurer = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return new TextMetrics(mb_strlen($text) * ('rtl' === $font->direction ? 16 : 8), 12, 4);
            }
        };
        foreach (['nowrap' => ['aaa', 24.0], 'pre' => ["aaa\nאב", 32.0]] as $whiteSpace => [$text, $width]) {
            $box = new Box(null, 'inline-block', ['font-size' => '16px', 'line-height' => '16px', 'direction' => 'rtl', 'unicode-bidi' => 'plaintext', 'white-space' => $whiteSpace], [], $text);
            $fragment = (new LayoutEngine($measurer))->layout($box, 16, 100);
            $this->assertSame($width, $fragment->bounds->width, $whiteSpace);
        }
        $result = (new HtmlRenderer())->render('<style>html,body,p{margin:0;font:16px/16px monospace}html,body,p{width:16px}p::before{content:"aaa";display:inline-block;direction:rtl;unicode-bidi:plaintext;white-space:nowrap}</style><p></p>', new RenderingContext(64, 100, $measurer));
        $bounds = $result->getBounds($result->getDocument()->querySelector('p'), 'before');
        $this->assertSame(24.0, $bounds[0]->width);
        $ops = $this->texts($result->getDisplayList()->getOperations());
        $this->assertSame(24.0, $ops[0]['width']);
        $this->assertSame('ltr', $ops[0]['direction']);
        $element = $result->getDocument()->querySelector('p');
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle('monospace', 16, 16), $measurer);
        $resolver->resolve($result->getDocument(), 16, 100);
        $this->assertSame('rtl', $resolver->getPseudoStyle($element, 'before')['direction']);
        $this->assertSame($element, $result->getElementAt(23, 8));
        // Like Chrome, a point of the viewport outside every box hits the root element
        $this->assertSame($result->getDocument()->documentElement, $result->getElementAt(47, 8));
    }

    public function testUnicodeParagraphSeparatorsDoNotForcePhysicalLineBreaks()
    {
        foreach (["...\u{2029}אבג", "\u{2029}אבג", "abc\u{2029}אבג"] as $text) {
            $ops = $this->texts($this->render($text)->getDisplayList()->getOperations());
            $this->assertCount(1, $ops);
            $this->assertSame($text, $ops[0]['text']);
            $this->assertSame(0.0, $ops[0]['x']);
            $this->assertSame('ltr', $ops[0]['direction']);
        }
        $ops = $this->texts($this->render("אבג\u{2029}abc")->getDisplayList()->getOperations());
        $this->assertCount(1, $ops);
        $this->assertSame(160.0, $ops[0]['x'] + $ops[0]['width']);
        $this->assertSame('rtl', $ops[0]['direction']);
    }

    public function testCollapsedSegmentBreaksAreNotUnicodeParagraphBoundaries()
    {
        $box = new Box(null, 'block', ['width' => '160px', 'font-size' => '16px', 'line-height' => '16px', 'direction' => 'rtl', 'unicode-bidi' => 'plaintext'], [new Box(null, 'inline', [], [], "...\nאבג")]);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 160, 160);
        $ops = $this->texts((new Painter())->paint($fragment)->getOperations());
        $this->assertSame(104.0, $ops[0]['x']);
        $this->assertSame('rtl', $ops[0]['direction']);
        $ops = $this->texts($this->render("...\nאבג")->getDisplayList()->getOperations());
        $this->assertSame(104.0, $ops[0]['x']);
        $this->assertSame('rtl', $ops[0]['direction']);
    }

    private function render(string $content, string $style = '', string $extra = '')
    {
        return (new HtmlRenderer())->render('<style>html,body,p{margin:0;font:16px/16px monospace}p{width:160px;direction:rtl;unicode-bidi:plaintext;text-align:justify;'.$style.'}'.$extra.'</style><p>'.$content.'</p>', new RenderingContext(200, 200));
    }

    private function texts(array $operations): array
    {
        return array_values(array_filter($operations, static fn (array $operation): bool => 'text' === $operation['type']));
    }
}
