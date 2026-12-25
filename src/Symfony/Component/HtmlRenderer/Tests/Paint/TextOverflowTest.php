<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Text\TextRun;
use Symfony\Component\HtmlRenderer\Text\TextSelection;

final class TextOverflowTest extends TestCase
{
    public function testNestedInlineStylesKeepFullSourceRunsAndUseBlockMarkerColor()
    {
        $result = (new HtmlRenderer())->render('<div style="width:24px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:blue">a<span style="color:red">bcdef</span></div>', new RenderingContext(100, 100, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16), [], 'html,body,div{display:block;margin:0}'));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(['a', 'bcdef', '…'], array_column($text, 'text'));
        $this->assertSame('#0000ff', $text[2]['color']);
        $this->assertSame(16.0, $text[2]['x']);
    }

    public function testAForcedBreakLeavesTheLinesAfterItElided()
    {
        $result = (new HtmlRenderer())->render('<div style="width:24px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><br>a<span>bcdef</span><br>gh</div>', new RenderingContext(100, 100, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16), [], 'html,body,div{display:block;margin:0}'));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertEqualsCanonicalizing(['a', 'bcdef', 'gh', '…'], array_column($text, 'text'));
    }

    public function testAtomicProviderBoundariesKeepTheCompleteShapedRun()
    {
        $measurer = new class implements TextMeasurerInterface {
            public array $queries = [];

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $this->queries[] = $text;

                return '…' === $text ? new TextMetrics(8, 12, 4, [0, 8]) : new TextMetrics(48, 12, 4, [0, 8, 16, 24, 32, 40, 48], [0, 2, 4, 6]);
            }
        };
        $text = new Fragment(null, new Rect(0, 0, 48, 16), ['font-size' => '16', '-renderer-baseline' => '12'], 'abcdef');
        $owner = new Fragment(null, new Rect(0, 0, 32, 16), ['display' => 'block', 'overflow' => 'hidden', 'text-overflow' => 'ellipsis', 'font-size' => '16', 'line-height' => '16'], null, [$text]);
        $operations = (new Painter($measurer))->paint($owner)->getOperations();
        $this->assertSame(['…', 'abcdef'], $measurer->queries);
        $this->assertSame(['abcdef', '…'], array_column(array_filter($operations, static fn (array $op): bool => 'text' === $op['type']), 'text'));
        $this->assertSame(16.0, array_values(array_filter($operations, static fn (array $op): bool => 'push-clip' === $op['type'] && false === ($op['clip-y'] ?? true)))[0]['width']);
    }

    public function testNullMapBudgetFailsBeforeAllocatingOrMeasuringPrefixes()
    {
        $measurer = new class implements TextMeasurerInterface {
            public array $queries = [];

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $this->queries[] = \strlen($text);

                return new TextMetrics(\strlen($text) * 8, 12, 4);
            }
        };
        $text = new Fragment(null, new Rect(0, 0, 16000, 16), [], str_repeat('a', 2000));
        $owner = new Fragment(null, new Rect(0, 0, 24, 16), ['overflow' => 'hidden', 'text-overflow' => 'ellipsis', 'line-height' => '16'], null, [$text]);
        try {
            (new Painter($measurer))->paint($owner);
            $this->fail('Expected the prefix work budget to reject the frame.');
        } catch (\LengthException) {
            $this->assertSame([3, 2000], $measurer->queries);
        }
    }

    public function testSelectionUsesOriginalClipWithoutAddingSourceCharacters()
    {
        $run = new TextRun(0, 4, new TextSelection(0, 4));
        $text = new Fragment(null, new Rect(0, 0, 32, 16), [], 'abcd', [], null, null, [], $run);
        $owner = new Fragment(null, new Rect(0, 0, 24, 16), ['overflow' => 'hidden', 'text-overflow' => 'ellipsis'], null, [$text]);
        $operations = (new Painter())->paint($owner)->getOperations();
        $this->assertSame(['abcd'], array_column(array_filter($operations, static fn (array $op): bool => 'text' === $op['type']), 'text'));
        $this->assertSame(4, $run->end);
    }

    public function testEllipsisDoesNotChangeTheElidedLinkHitTarget()
    {
        $context = new RenderingContext(100, 100, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16), [], 'html,body,div{display:block;margin:0}');
        $html = '<div style="width:24px;white-space:nowrap;overflow:hidden;text-overflow:%s"><a id="target" href="/original">longer</a></div>';
        $renderer = new HtmlRenderer();
        $clipped = $renderer->render(\sprintf($html, 'clip'), $context);
        $ellipsed = $renderer->render(\sprintf($html, 'ellipsis'), $context);
        $this->assertSame('target', $clipped->getElementAt(20, 8)->id);
        $this->assertSame('target', $ellipsed->getElementAt(20, 8)->id);
        $this->assertSame($clipped->getTextPosition($clipped->getDocument()->querySelector('a'), 20, 8), $ellipsed->getTextPosition($ellipsed->getDocument()->querySelector('a'), 20, 8));
    }

    public function testDefaultClipDoesNotRequestPaintMeasurements()
    {
        $measurer = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                throw new \LogicException('Ordinary painting must not measure this source again.');
            }
        };
        $text = new Fragment(null, new Rect(0, 0, 16000, 16), [], str_repeat('a', 2000));
        $owner = new Fragment(null, new Rect(0, 0, 24, 16), ['overflow' => 'hidden'], null, [$text]);
        $this->assertNotEmpty((new Painter($measurer))->paint($owner)->getOperations());
    }

    public function testNonMonotonicVisualMapDoesNotUseLogicalPrefixSearch()
    {
        $measurer = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return '…' === $text ? new TextMetrics(8, 12, 4, [0, 8]) : new TextMetrics(32, 12, 4, [0, 8, 24, 16, 32]);
            }
        };
        $text = new Fragment(null, new Rect(0, 0, 32, 16), ['font-size' => '16', '-renderer-baseline' => '12'], 'abcd');
        $owner = new Fragment(null, new Rect(0, 0, 24, 16), ['overflow' => 'hidden', 'text-overflow' => 'ellipsis', 'font-size' => '16', 'line-height' => '16'], null, [$text]);
        $texts = array_values(array_filter((new Painter($measurer))->paint($owner)->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame('abcd', $texts[0]['text']);
        $this->assertSame('…', $texts[1]['text']);
        $this->assertSame(8.0, $texts[1]['x']);
    }

    public function testRightToLeftPhysicalEndUsesTheCompleteDecreasingMap()
    {
        $measurer = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return '…' === $text ? new TextMetrics(8, 12, 4, [8, 0]) : new TextMetrics(48, 12, 4, [48, 40, 32, 24, 16, 8, 0]);
            }
        };
        $style = ['direction' => 'rtl', 'font-size' => '16', 'line-height' => '16', '-renderer-baseline' => '12'];
        $text = new Fragment(null, new Rect(-24, 0, 48, 16), $style, 'abcdef');
        $owner = new Fragment(null, new Rect(0, 0, 24, 16), $style + ['overflow' => 'hidden', 'text-overflow' => 'ellipsis'], null, [$text]);
        $operations = (new Painter($measurer))->paint($owner)->getOperations();
        $texts = array_values(array_filter($operations, static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame('abcdef', $texts[0]['text']);
        $this->assertSame(0.0, $texts[1]['x']);
        $this->assertSame('rtl', $texts[1]['direction']);
    }

    public function testRelativeInlineGapDoesNotSeparateMarkerFromRetainedText()
    {
        $result = (new HtmlRenderer())->render('<div style="width:24px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">a<span style="position:relative;left:8px">bcdef</span></div>', new RenderingContext(100, 100, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16), [], 'html,body,div{display:block;margin:0}'));
        $markers = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && '…' === $op['text']));
        $this->assertSame(8.0, $markers[0]['x']);
    }

    public function testMarkerLeavesChildOpacityAndFilterBeforePainting()
    {
        $context = new RenderingContext(100, 100, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16), [], 'html,body,div{display:block;margin:0}');
        $result = (new HtmlRenderer())->render('<div style="width:32px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;opacity:.7;transform:translateX(20px)">a<span style="opacity:.2;filter:blur(1px)">bcdef</span></div>', $context);
        $opacities = [1.0];
        $filters = 0;
        $transforms = 0;
        $found = false;
        foreach ($result->getDisplayList() as $operation) {
            if ('push-opacity' === $operation['type']) {
                $opacities[] = end($opacities) * $operation['opacity'];
            } elseif ('pop-opacity' === $operation['type']) {
                array_pop($opacities);
            } elseif ('push-filter' === $operation['type']) {
                ++$filters;
            } elseif ('pop-filter' === $operation['type']) {
                --$filters;
            } elseif ('push-transform' === $operation['type']) {
                ++$transforms;
            } elseif ('pop-transform' === $operation['type']) {
                --$transforms;
            } elseif ('text' === $operation['type'] && '…' === $operation['text']) {
                $found = true;
                $this->assertSame(.7, end($opacities));
                $this->assertSame(0, $filters);
                $this->assertSame(1, $transforms);
            }
        }
        $this->assertTrue($found);
    }

    public function testInlineMarkerPreservesSiblingAndPositionedPaintOrder()
    {
        $result = (new HtmlRenderer())->render('<div style="position:relative;width:24px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">longer<span style="position:absolute;left:0;top:0">overlay</span></div><div>after</div>', new RenderingContext(100, 100, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16), [], 'html,body,div{display:block;margin:0}'));
        $texts = array_values(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'text'));
        $this->assertSame(['after', 'longer', 'overlay'], array_values(array_filter($texts, static fn (string $text): bool => '…' !== $text)));
        $this->assertLessThan(array_search('…', $texts, true), array_search('longer', $texts, true));
        $this->assertLessThan(array_search('overlay', $texts, true), array_search('…', $texts, true));
    }

    public function testEndEllipsisPaintsWithoutTruncatingTheDocumentOrLayout()
    {
        $renderer = new HtmlRenderer();
        $context = new RenderingContext(100, 100, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16), [], 'html,body,div{display:block;margin:0}');
        $html = '<div style="width:24px;white-space:nowrap;overflow:hidden;text-overflow:%s">longer</div>';
        $clipped = $renderer->render(\sprintf($html, 'clip'), $context);
        $ellipsed = $renderer->render(\sprintf($html, 'ellipsis'), $context);
        $element = $ellipsed->getDocument()->querySelector('div');
        $this->assertSame('longer', $element->textContent);
        $this->assertEquals($clipped->getBounds($clipped->getDocument()->querySelector('div'))[0], $ellipsed->getBounds($element)[0]);
        $this->assertEquals($clipped->getBounds($clipped->getDocument()->querySelector('div')->firstChild), $ellipsed->getBounds($element->firstChild));
        $texts = array_column(array_filter(iterator_to_array($ellipsed->getDisplayList()), static fn (array $operation): bool => 'text' === $operation['type']), 'text');
        $this->assertStringContainsString('…', implode('', $texts));
    }
}
