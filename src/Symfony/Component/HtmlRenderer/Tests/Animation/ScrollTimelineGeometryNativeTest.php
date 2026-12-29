<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Animation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ScrollTimelineGeometryNativeTest extends TestCase
{
    #[DataProvider('nativeCases')]
    public function testScrollAndViewRangesMatchNativeGeometry(array $scene, array $record)
    {
        [$width, $height] = $record['viewport'];
        $session = new HtmlRenderer()->createSession($scene['html'], new RenderingContext($width, $height));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $target = $document->querySelector($scene['selector']);
        $scroller = $document->querySelector($scene['scroll']['selector']);
        $session->render();
        $session->scroll($scroller, 0, $scene['scroll']['top']);
        $result = $session->render();
        $this->assertEqualsWithDelta((float) $record['styles']['opacity'], (float) $result->getComputedStyle($target)['opacity'], 1e-12);
        $this->assertFalse($session->isAnimating());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($target, $document->querySelector($scene['selector']));
    }

    #[DataProvider('zeroCases')]
    public function testADeviceMinimumDoesNotCreateAPortInAZeroHeightScroller(array $scene, array $record)
    {
        $metrics = new class implements LayoutMetricsInterface {
            public array $minimumRequests = [];

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                if ('view-timeline-viewport' === $property) {
                    $this->minimumRequests[] = $length;

                    return max(16.0, $length);
                }

                return $length;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
        [$width, $height] = $record['viewport'];
        $session = new HtmlRenderer()->createSession($scene['html'], new RenderingContext($width, $height, null, null, $metrics));
        $result = $session->render();
        $target = $session->getDocument()->getElementById('target');
        $this->assertEqualsWithDelta((float) $record['styles']['opacity'], (float) $result->getComputedStyle($target)['opacity'], 1e-12);
        $this->assertSame([], $metrics->minimumRequests);
        $this->assertFalse($session->isAnimating());
    }

    public static function zeroCases(): iterable
    {
        foreach (self::nativeCases() as $name => [$scene, $record]) {
            if ('zero' === $scene['name']) {
                yield $name => [$scene, $record];
            }
        }
    }

    public static function nativeCases(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/ScrollTimelineNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        $scenes = array_column($data['scenes'], null, 'name');
        foreach ($data['records'] as $record) {
            yield $record['name'].' '.implode('x', $record['viewport']) => [$scenes[$record['name']], $record];
        }
    }
}
