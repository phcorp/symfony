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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class MarqueeStyleReuseTest extends TestCase
{
    #[DataProvider('viewports')]
    public function testClockFramesReuseMatchingWhileLayoutAndSourceInvalidationRemainFresh(int $width, int $height, int $dpr)
    {
        $metrics = new MarqueeStyleReuseMetrics();
        $html = '<style>body{margin:0;font:16px/16px monospace}marquee{width:48px;height:16px}p.hot{color:blue}@media(min-width:23ch){p{--matched:1}}</style><marquee scrollamount="8">Hi</marquee><p id="target">Static</p>';
        $context = new RenderingContext($width, $height, null, null, $metrics, null, ['resolution' => $dpr], null, [], null, null, null, false, true);
        $session = new HtmlRenderer()->createSession($html, $context);
        $full = new HtmlRenderer()->createSession($html, $context);
        $session->render();
        $full->render();
        foreach ([.085, .085, .085] as $advance) {
            $session->advance($advance);
            $full->advance($advance);
            $full->invalidate();
            $metrics->queries = 0;
            $formatting = $metrics->formatting;
            $actual = $session->render();
            $this->assertSame(0, $metrics->queries);
            $this->assertGreaterThan($formatting, $metrics->formatting);
            $expected = $full->render();
            $this->assertSame($expected->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations());
        }
        $target = $session->getDocument()->getElementById('target');
        $target->setAttribute('class', 'hot');
        $session->advance(.085);
        $metrics->queries = 0;
        $this->assertSame('blue', $session->render()->getComputedStyle($target)['color']);
        $this->assertSame(1, $metrics->queries);
        $replacement = $target->cloneNode(true);
        $this->assertInstanceOf(\Dom\Element::class, $replacement);
        $target->replaceWith($replacement);
        $session->advance(.085);
        $metrics->queries = 0;
        $result = $session->render();
        $this->assertSame(1, $metrics->queries);
        $this->assertSame([], $result->getComputedStyle($target));
        $this->assertSame('blue', $result->getComputedStyle($replacement)['color']);
    }

    #[DataProvider('viewports')]
    public function testCssAnimationMatchingStillReusesItsPreparedCascadeBesideMarqueeMotion(int $width, int $height, int $dpr)
    {
        $metrics = new MarqueeStyleReuseMetrics();
        $html = '<style>body{margin:0;font:16px/16px monospace}marquee{width:48px;height:16px}@keyframes fade{from{color:red}to{color:blue}}p{animation:fade 1s linear infinite}@media(min-width:23ch){p{--matched:1}}</style><marquee scrollamount="8">Hi</marquee><p id="target">Animated</p>';
        $context = new RenderingContext($width, $height, null, null, $metrics, null, ['resolution' => $dpr], null, [], null, null, null, false, true);
        $actual = new HtmlRenderer()->createSession($html, $context);
        $full = new HtmlRenderer()->createSession($html, $context);
        foreach ([0.0, .125, .125, .125] as $index => $advance) {
            $actual->advance($advance);
            $full->advance($advance);
            $full->invalidate();
            $metrics->queries = 0;
            $result = $actual->render();
            $this->assertSame($index > 1 ? 0 : 1, $metrics->queries);
            $this->assertSame($full->render()->getDisplayList()->getOperations(), $result->getDisplayList()->getOperations());
        }
    }

    public static function viewports(): iterable
    {
        foreach ([[390, 844], [768, 1024], [1440, 900]] as [$width, $height]) {
            foreach ([1, 2] as $dpr) {
                yield $width.'x'.$height.'x'.$dpr => [$width, $height, $dpr];
            }
        }
    }
}

final class MarqueeStyleReuseMetrics implements LayoutMetricsInterface
{
    public int $queries = 0;
    public int $formatting = 0;

    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        if (23.0 === $number && 'ch' === $unit) {
            ++$this->queries;
        }

        return $resolved;
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
    {
        ++$this->formatting;

        return $length;
    }

    public function outsideMarkerGutter(float $naturalGroupWidth): float
    {
        return 0.0;
    }

    public function scrollbarThickness(bool $vertical, bool $thin = false): float
    {
        return 0.0;
    }

    public function distribute(array $lengths, bool $vertical): array
    {
        return $lengths;
    }
}
