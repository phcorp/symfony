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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class BorderWidthKeywordTest extends TestCase
{
    #[DataProvider('provideElements')]
    public function testKeywordProvenanceSurvivesUsedBorderGeometry(string $element)
    {
        $result = (new HtmlRenderer())->render('<!doctype html><'.$element.' style="border:thick solid red;width:20px;height:20px">X</'.$element.'>', new RenderingContext(200, 200, null, null, null, null, [], ''));
        $ops = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'border' === $op['type']));
        $this->assertNotEmpty($ops);
        foreach ($ops as $op) {
            $this->assertSame(5.0, $op['thickness']);
            $this->assertSame('thick', $op['width-keyword'] ?? null);
        }
    }

    #[DataProvider('fragmentedKeywords')]
    public function testFragmentedInlineBordersKeepTheAuthoredKeywordOnEachPaintedSide(string $mode, string $keyword)
    {
        $html = '<!doctype html><style>html,body{margin:0;padding:0;font:16px/16px monospace}p{margin:0;width:21ch}span{border:'.$keyword.' solid red;padding:0 1ch;box-decoration-break:'.$mode.'}</style><p>Say <span id="span">one two three four five six seven</span> now.</p>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 100));
        $result = $session->render();
        $borders = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'border' === $op['type']));
        $this->assertGreaterThan(1, \count($borders));
        $this->assertCount(\count($result->getBounds($session->getDocument()->getElementById('span'))), $borders);
        foreach ($borders as $border) {
            if (!isset($border['sides'])) {
                $this->assertSame($keyword, $border['width-keyword'] ?? null);
                continue;
            }
            foreach ($border['sides'] as $side) {
                if ($side['thickness'] > 0) {
                    $this->assertSame($keyword, $side['width-keyword'] ?? null);
                }
            }
        }
    }

    public static function fragmentedKeywords(): iterable
    {
        foreach (['clone', 'slice'] as $mode) {
            foreach (['thin', 'medium', 'thick'] as $keyword) {
                yield $mode.' '.$keyword => [$mode, $keyword];
            }
        }
    }

    public static function provideElements(): iterable
    {
        yield ['div'];
        yield ['span'];
        yield ['fieldset'];
    }

    public function testMixedSidesKeepKeywordAndEqualNumericWidthsDistinct()
    {
        $html = '<!doctype html><div style="width:20px;height:20px;border:5px solid red;border-top-width:thick;border-right-width:thin;border-bottom-width:medium"></div>';
        $ops = (new HtmlRenderer())->render($html, new RenderingContext(200, 200, null, null, null, null, [], ''))->getDisplayList()->getOperations();
        $border = array_values(array_filter($ops, static fn (array $op): bool => 'border' === $op['type']))[0];
        foreach (['top' => ['thick', 5.0], 'right' => ['thin', 1.0], 'bottom' => ['medium', 3.0]] as $side => [$keyword, $width]) {
            $this->assertSame($keyword, $border['sides'][$side]['width-keyword'] ?? null);
            $this->assertSame($width, $border['sides'][$side]['thickness']);
        }
        $this->assertArrayNotHasKey('width-keyword', $border['sides']['left']);
        $this->assertSame(5.0, $border['sides']['left']['thickness']);
        $this->assertArrayNotHasKey('width-keyword', $border);
    }

    public function testCustomPropertiesInheritanceAndMutationsDoNotLeaveStaleProvenance()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><div style="--w:thick;border:var(--w) solid red"><i id="child" style="display:block;border-width:inherit;border-style:solid;width:20px;height:20px"></i></div>', new RenderingContext(200, 200, null, null, null, null, [], ''));
        $child = $session->getDocument()->getElementById('child');
        $borders = static fn ($result): array => array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'border' === $op['type']));
        $before = $borders($session->render());
        $this->assertCount(2, $before);
        $this->assertSame(['thick', 'thick'], array_column($before, 'width-keyword'));
        $session->getDocument()->querySelector('div')->setAttribute('style', 'border:5px solid red');
        $session->invalidate();
        $after = $borders($session->render());
        $this->assertCount(2, $after);
        foreach ($after as $border) {
            $this->assertArrayNotHasKey('width-keyword', $border);
            $this->assertSame(5.0, $border['thickness']);
        }
        $this->assertSame($child, $session->getDocument()->getElementById('child'));
    }

    public function testNumericAndMathematicalWidthsKeepTheSameGeometryWithoutAKeyword()
    {
        $frames = [];
        foreach (['thick', '5px', 'calc(2px + 3px)'] as $width) {
            $session = (new HtmlRenderer())->createSession('<!doctype html><div style="border:'.$width.' solid red;width:20px;height:20px"></div>', new RenderingContext(200, 200, null, null, null, null, [], ''));
            $result = $session->render();
            $rect = $result->getBounds($session->getDocument()->querySelector('div'))[0];
            $border = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'border' === $op['type']))[0];
            $this->assertSame(5.0, $border['thickness']);
            if ('thick' !== $width) {
                $this->assertArrayNotHasKey('width-keyword', $border);
            }
            $frames[] = [$rect->x, $rect->y, $rect->width, $rect->height];
        }
        $this->assertSame($frames[0], $frames[1]);
        $this->assertSame($frames[0], $frames[2]);
        $ops = (new HtmlRenderer())->render('<!doctype html><div style="border-width:thick;border-style:none">X</div>', new RenderingContext(200, 200, null, null, null, null, [], ''))->getDisplayList()->getOperations();
        $this->assertSame([], array_values(array_filter($ops, static fn (array $op): bool => 'border' === $op['type'])));
    }

    public function testUsedBorderAndPaddingGeometryRetainsFractionalValuesUnderLowPrecision()
    {
        $precision = ini_set('precision', '3');
        try {
            $ops = (new HtmlRenderer())->render('<!doctype html><div style="width:20px;height:20px;border:1.234567891px solid red;padding:2.345678912px;background:blue;background-clip:content-box"></div>', new RenderingContext(200, 200, null, null, null, null, [], ''))->getDisplayList()->getOperations();
            // Like Chrome's: the border snapped down to whole pixels, the padding truncated to layout units of 1/64 pixel
            $border = array_values(array_filter($ops, static fn (array $op): bool => 'border' === $op['type']))[0];
            $this->assertSame(1.0, $border['thickness']);
            $background = array_values(array_filter($ops, static fn (array $op): bool => 'rectangle' === $op['type']))[0];
            $this->assertEqualsWithDelta(1 + 2.34375, $background['x'], 1e-12);
            $this->assertEqualsWithDelta(1 + 2.34375, $background['y'], 1e-12);
            $this->assertEqualsWithDelta(20.0, $background['width'], 1e-12);
        } finally {
            ini_set('precision', $precision);
        }
    }
}
