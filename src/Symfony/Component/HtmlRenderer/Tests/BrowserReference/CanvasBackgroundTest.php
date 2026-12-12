<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\BrowserReference;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Paint\BackgroundCompositor;
use Symfony\Component\HtmlRenderer\RenderingContext;

class CanvasBackgroundTest extends TestCase
{
    #[DataProvider('opaqueCases')]
    public function testChromeCanvasPixels(string $name)
    {
        [$result, $reference] = $this->render($name);
        foreach ($reference['probes'] as $probe) {
            [$x, $y] = $probe['point'];
            [$rgb, $alpha] = BackgroundCompositor::sample($result->getDisplayList()->getOperations(), $x + 0.5, $y + 0.5, static fn () => throw new \LogicException('An image is outside this background-only fixture.'));
            self::assertSame($probe['rgba'], [...array_map(static fn ($v) => (int) round(255 * ($v * $alpha + 1 - $alpha)), $rgb), 255], $name.' at '.$x.','.$y);
        }
    }

    public static function opaqueCases(): iterable
    {
        foreach (['root', 'root-overrides', 'display-none', 'root-contain', 'body-contain', 'gradient', 'none-list', 'body-visibility', 'html-visibility', 'body-contain-size', 'body-contain-style', 'html-contain-size', 'html-contain-style', 'root-text-clip', 'body-text-clip', 'root-content-clip', 'body-content-clip', 'body-current-color', 'html-overflow', 'body-overflow', 'html-radius', 'body-radius', 'both-radius', 'root-own-radius'] as $name) {
            yield $name => ['canvas-'.$name];
        }
    }

    #[DataProvider('alphaCases')]
    public function testAlphaIsPaintedOnceWithoutChangingComputedStyles(string $name, int $count)
    {
        [$result] = $this->render($name);
        $operations = $result->getDisplayList()->getOperations();
        self::assertCount($count, $operations);
        self::assertSame(0.5, \Symfony\Component\HtmlRenderer\Css\ColorValue::parse($operations[0]['color'])[1]);
        self::assertSame([0.0, 0.0, 400.0, 300.0], [$operations[0]['x'], $operations[0]['y'], $operations[0]['width'], $operations[0]['height']]);
        $element = $result->getDocument()->querySelector('body');
        self::assertNotSame('transparent', $result->getComputedStyle($element)['background-color']);
    }

    public static function alphaCases(): iterable
    {
        yield ['canvas-body-alpha', 1];
        yield ['canvas-root-alpha', 2];
    }

    public function testAnImageUsesRootPositioningAndViewportPainting()
    {
        [$result, $reference] = $this->render('canvas-image');
        $operations = $result->getDisplayList()->getOperations();
        self::assertCount(1, $operations);
        $image = $operations[0];
        self::assertSame('background-image', $image['type']);
        self::assertSame([0.0, 0.0, 400.0, 300.0], [$image['x'], $image['y'], $image['width'], $image['height']]);
        self::assertSame(200.0, $image['pattern']['x']['size']);
        self::assertSame(18.0, $image['pattern']['y']['size']);
        self::assertSame(50.0, $image['pattern']['x']['start']);
        self::assertSame(9.0, $image['pattern']['y']['start']);
        self::assertSame([0, 0, 400, 36], $reference['elements']['html']['bounds']);
        self::assertSame('image/svg+xml', $image['mime-type']);
        self::assertStringContainsString('<svg', $image['data']);
    }

    public function testBodyFontMetricsResolveCanvasImageLengths()
    {
        [$result] = $this->render('canvas-body-em-size');
        $image = $result->getDisplayList()->getOperations()[0];
        self::assertSame(32.0, $image['pattern']['x']['size']);
        self::assertSame(32.0, $image['pattern']['y']['size']);
    }

    public function testRootMarginsOffsetTheCanvasImagePositioningArea()
    {
        [$result, $reference] = $this->render('canvas-root-margin');
        $image = $result->getDisplayList()->getOperations()[0];
        self::assertSame([12, 12, 376, 36], $reference['elements']['html']['bounds']);
        self::assertSame(188.0, $image['pattern']['x']['size']);
        self::assertSame(18.0, $image['pattern']['y']['size']);
        self::assertSame(59.0, $image['pattern']['x']['start']);
        self::assertSame(21.0, $image['pattern']['y']['start']);
    }

    public function testCanvasParticipatesInRootOpacityButNotBodyOpacity()
    {
        [$root] = $this->render('canvas-html-opacity');
        self::assertSame(['push-opacity', 'rectangle', 'pop-opacity'], array_column($root->getDisplayList()->getOperations(), 'type'));
        [$body] = $this->render('canvas-body-opacity');
        self::assertSame(['rectangle', 'push-opacity', 'pop-opacity'], array_column($body->getDisplayList()->getOperations(), 'type'));
    }

    public function testRootFiltersApplyToTheCanvasButBodyFiltersDoNot()
    {
        [$root, $reference] = $this->render('canvas-html-filter');
        $operations = $root->getDisplayList()->getOperations();
        self::assertSame(['push-filter', 'rectangle', 'pop-filter'], array_column($operations, 'type'));
        $color = \Symfony\Component\HtmlRenderer\Css\ColorValue::parse($operations[1]['color']);
        $rgb = (new \Symfony\Component\HtmlRenderer\Paint\Filter($operations[0]['functions']))->apply(array_map(static fn ($v) => (int) round(255 * $v), $color[0]));
        foreach ($reference['probes'] as $probe) {
            self::assertSame($probe['rgba'], [...$rgb, 255]);
        }
        [$body] = $this->render('canvas-body-filter');
        self::assertSame(['rectangle', 'push-filter', 'pop-filter'], array_column($body->getDisplayList()->getOperations(), 'type'));
    }

    public function testBodyTransformsDoNotTransformTheCanvas()
    {
        [$result] = $this->render('canvas-body-transform');
        $operations = $result->getDisplayList()->getOperations();
        // The translated body reaches x=412, so the viewport scrolls and clips it, as in Chrome; the canvas stays outside that clip
        self::assertSame(['rectangle', 'push-clip', 'push-transform', 'pop-transform', 'pop-clip'], array_column($operations, 'type'));
        self::assertSame([0.0, 0.0, 400.0, 300.0], [$operations[1]['x'], $operations[1]['y'], $operations[1]['width'], $operations[1]['height']]);
    }

    public function testPropagatedCanvasIsOutsideTheRootTransform()
    {
        [$result] = $this->render('canvas-html-transform');
        self::assertSame(['rectangle', 'push-transform', 'pop-transform'], array_column($result->getDisplayList()->getOperations(), 'type'));
    }

    public function testRootCanvasImageIsOutsideTheRootTransform()
    {
        [$result] = $this->render('canvas-root-own-transform-image');
        self::assertSame(['background-image', 'push-transform', 'pop-transform'], array_column($result->getDisplayList()->getOperations(), 'type'));
        $image = $result->getDisplayList()->getOperations()[0];
        self::assertSame(0.0, $image['pattern']['x']['start']);
        self::assertSame(0.0, $image['pattern']['y']['start']);
        self::assertSame(32.0, $image['pattern']['x']['size']);
    }

    public function testFragmentPaintingKeepsTheOrdinaryElementBackground()
    {
        [$result] = $this->render('canvas-body-alpha');
        $operations = (new \Symfony\Component\HtmlRenderer\Paint\Painter())->paint($result->getLayout())->getOperations();
        self::assertCount(1, $operations);
        self::assertSame([8.0, 8.0, 384.0, 20.0], [$operations[0]['x'], $operations[0]['y'], $operations[0]['width'], $operations[0]['height']]);
    }

    public function testSourcePseudoBackgroundAndBordersArePreserved()
    {
        $html = '<style>body{height:20px;background:blue;border:1px solid green}body::before{content:"";display:block;width:10px;height:10px;background:red}</style>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(400, 300));
        $operations = $result->getDisplayList()->getOperations();
        self::assertCount(1, array_filter($operations, static fn ($operation) => 'border' === $operation['type']));
        $rectangles = array_values(array_filter($operations, static fn ($operation) => 'rectangle' === $operation['type']));
        self::assertCount(2, $rectangles);
        self::assertSame('blue', $rectangles[0]['color']);
        self::assertSame('red', $rectangles[1]['color']);
        self::assertSame('blue', $result->getComputedStyle($result->getDocument()->querySelector('body'))['background-color']);
    }

    private function render(string $name): array
    {
        $directory = __DIR__.'/../Fixtures/BrowserReference/canvas/';
        $html = file_get_contents($directory.$name.'.html');
        $reference = json_decode(file_get_contents($directory.$name.'.json'), true, 512, \JSON_THROW_ON_ERROR);
        // Isolate canvas behavior from the separately tested default UA margin policy.
        $context = new RenderingContext(400, 300, null, null, null, new FontStyle('Times', 16, 18), [], 'body { margin: 8px; }');

        return [(new HtmlRenderer())->render($html, $context), $reference];
    }
}
