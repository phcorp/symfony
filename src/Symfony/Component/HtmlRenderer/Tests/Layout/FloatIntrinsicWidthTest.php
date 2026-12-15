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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FloatIntrinsicWidthTest extends TestCase
{
    #[DataProvider('browserCases')]
    public function testOwnerAndInFlowFloatBoundsKeepTheMeasuredBrowserSize(array $case)
    {
        $document = \Dom\HTMLDocument::createFromString($case['html']);
        $source = $document->saveHtml();
        $owner = $document->getElementById('owner');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160, null, null, null, new FontStyle('monospace', 16, 16)));
        $nodes = iterator_to_array($document->querySelectorAll('#host,#owner,span'));
        foreach ($nodes as $i => $node) {
            if ($i > 1 && \in_array($result->getComputedStyle($node)['position'] ?? 'static', ['absolute', 'fixed'], true)) {
                continue;
            }
            $actual = $result->getBounds($node)[0];
            foreach (['x', 'y', 'width', 'height'] as $axis => $property) {
                $this->assertEqualsWithDelta($case['result']['rects'][$i][$axis], $actual->$property, 1e-12, $case['name'].' '.$i.' '.$property);
            }
        }
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($owner, $document->getElementById('owner'));
    }

    #[DataProvider('declinedOwners')]
    public function testDeclinedOwnersKeepOnlyTheirPlacementGapQueries(string $content, string $ownerStyle)
    {
        $gaps = 0;
        $metrics = self::metrics(static function () use (&$gaps): float {
            ++$gaps;

            return 0;
        });
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body{margin:0}</style><div style="position:absolute;left:0;'.$ownerStyle.'">'.$content.'</div>');
        (new HtmlRenderer())->render($document, new RenderingContext(160, 160, null, null, $metrics));
        $this->assertSame(str_contains($content, '>C</span>') ? 3 : 2, $gaps);
    }

    public function testLargeRunReleasesCollectedSourcesAfterGapFailure()
    {
        $gaps = 0;
        $stop = new \RuntimeException('All validated float contributions reached the gap policy.');
        $metrics = self::metrics(static function () use (&$gaps, $stop): float {
            if (100000 === ++$gaps) {
                throw $stop;
            }

            return 0;
        });
        $float = new Box(null, 'block', ['float' => 'left', 'width' => '1px', 'height' => '1px']);
        $owner = new Box(null, 'block', ['width' => 'max-content'], array_fill(0, 100000, $float));
        $engine = new LayoutEngine(new MonospaceTextMeasurer(), $metrics);
        try {
            $engine->layout($owner, 100000, 100);
            $this->fail('The measurement policy must be called after the complete contribution pass.');
        } catch (\RuntimeException $e) {
            $this->assertSame($stop, $e, $e->getMessage());
        }
        $this->assertSame(100000, $gaps);
        $weak = \WeakReference::create($float);
        unset($owner, $float);
        $engine->layout(new Box(null, 'block'), 100, 100);
        $this->assertNull($weak->get());
    }

    public static function declinedOwners(): iterable
    {
        yield 'negative contribution' => ['<span style="float:left;width:40px;margin-right:-60px">A</span><span style="float:left;width:32px;clear:left">B</span>', ''];
        yield 'percentage contribution' => ['<span style="float:left;width:50%">A</span><span style="float:left;width:32px;clear:left">B</span>', ''];
        yield 'negative second contribution' => ['<span style="float:left;width:40px">A</span><span style="float:left;width:32px;margin-right:-60px;clear:left">B</span>', ''];
        yield 'percentage second contribution' => ['<span style="float:left;width:40px">A</span><span style="float:left;width:50%;clear:left">B</span>', ''];
        yield 'negative second margin with positive used width' => ['<span style="float:left;width:40px">A</span><span style="float:left;width:32px;margin-right:-1px;clear:left">B</span>', ''];
        yield 'negative last contribution' => ['<span style="float:left;width:40px">A</span><span style="float:left;width:32px">B</span><span style="float:left;width:32px;margin-right:-60px;clear:left">C</span>', ''];
        yield 'percentage last contribution' => ['<span style="float:left;width:40px">A</span><span style="float:left;width:32px">B</span><span style="float:left;width:50%;clear:left">C</span>', ''];
        yield 'math last contribution' => ['<span style="float:left;width:40px">A</span><span style="float:left;width:32px">B</span><span style="float:left;width:calc(16px + 16px);clear:left">C</span>', ''];
        yield 'custom used-negative second contribution' => ['<span style="float:left;width:40px">A</span><span style="float:left;width:32px;margin-right:60px;clear:left">B</span>', ''];
        yield 'intervening text' => ['<span style="float:left">A</span>X<span style="float:left">B</span>', ''];
        yield 'intervening break' => ['<span style="float:left">A</span><br><span style="float:left">B</span>', ''];
        yield 'vertical owner' => ['<span style="float:left">A</span><span style="float:left">B</span>', 'writing-mode:vertical-rl'];
    }

    public static function browserCases(): iterable
    {
        $receipt = json_decode(file_get_contents(__DIR__.'/../Fixtures/float-intrinsic-chrome.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($receipt['cases'] as $case) {
            if (!str_contains($case['name'], 'textwidths') && 'intervening-text' !== $case['name']) {
                yield $case['name'] => [$case];
            }
        }
    }

    private static function metrics(\Closure $gap): LayoutMetricsInterface
    {
        return new class($gap) implements LayoutMetricsInterface {
            public function __construct(private readonly \Closure $gap)
            {
            }

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return 'px' === $unit && 60.0 === $number ? -60.0 : $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                if ('float-exclusion-gap' === $property) {
                    return ($this->gap)();
                }

                return $length;
            }

            public function outsideMarkerGutter(float $width): float
            {
                return 0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
    }
}
