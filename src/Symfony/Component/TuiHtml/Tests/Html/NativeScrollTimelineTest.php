<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

class NativeScrollTimelineTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testCoreTimelinePreservesTheExistingOverflowDetectionWithoutClockFrames(Density $density, int $scale)
    {
        foreach ([['hidden', 'height:2', '<div style="height:2"><div>one</div><div>two</div><div>three</div><div>four</div></div>', 'block'], ['auto', 'max-height:4', '<div>one</div>', 'none'], ['auto', 'max-height:2', '<div>one<br>two<br>three<br>four</div>', 'block']] as [$overflow, $size, $content, $expected]) {
            $tui = new Tui(null, new VirtualTerminal(50, 20));
            $view = null;
            try {
                $html = '<style>@keyframes DetectOverflow{from,to{--More:block}}#box{overflow:'.$overflow.';'.$size.';--More:none;animation:linear DetectOverflow;animation-timeline:scroll(self)}#more{display:var(--More)}</style><div id="box">'.$content.'<p id="more">More</p></div>';
                $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
                $view->getRoot()->setMediaContext(new MediaContext(50, 20)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
                $view->mount($tui);
                $tui->start();
                $tui->processRender();
                self::assertSame($expected, $view->getSession()->render()->getComputedStyle($view->getById('more'))['display'] ?? null);
                self::assertFalse($view->getSession()->isAnimating());
                self::assertNull(new \ReflectionProperty($view->getRoot(), 'scheduledTickId')->getValue($view->getRoot()));
                if ('block' === $expected && 'auto' === $overflow) {
                    $view->getSession()->scroll($view->getById('box'), 0, 16 * $scale);
                    $tui->requestRender();
                    $tui->processRender();
                    self::assertSame('block', $view->getSession()->render()->getComputedStyle($view->getById('more'))['display'] ?? null);
                    self::assertFalse($view->getSession()->isAnimating());
                    self::assertNull(new \ReflectionProperty($view->getRoot(), 'scheduledTickId')->getValue($view->getRoot()));
                }
            } finally {
                $view?->unmount();
                $tui->stop();
            }
        }
    }

    #[DataProvider('profiles')]
    public function testNearestAndRootTimelinesFollowTheExistingTuiScrollContainers(Density $density, int $scale)
    {
        foreach (['nearest', 'root'] as $kind) {
            // The root gives its overflow to the viewport, which must then be as short as the root to scroll
            $rows = 'root' === $kind ? 2 : 20;
            $tui = new Tui(null, new VirtualTerminal(50, $rows));
            $view = null;
            try {
                $selector = 'root' === $kind ? ':root' : '#box';
                $html = '<style>@keyframes fade{from{opacity:0}to{opacity:1}}'.$selector.'{height:2;overflow:auto}#target{opacity:0;animation:fade linear;animation-timeline:scroll('.$kind.')}</style><div id="box"><p id="target">one<br>two<br>three<br>four</p></div>';
                if ('root' === $kind) {
                    $html = str_replace('<p id="target">', '<div style="overflow:auto;height:4"><p id="target">', $html);
                    $html = str_replace('</p></div>', '</p></div></div>', $html);
                }
                $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
                $view->getRoot()->setMediaContext(new MediaContext(50, $rows)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
                $view->mount($tui);
                $tui->start();
                $tui->processRender();
                self::assertSame('0', $view->getSession()->render()->getComputedStyle($view->getById('target'))['opacity'] ?? null);
                $scroller = 'root' === $kind ? $view->getDocument()->documentElement : $view->getById('box');
                $view->getSession()->scroll($scroller, 0, 16 * $scale);
                $tui->requestRender();
                $tui->processRender();
                self::assertSame('0.5', $view->getSession()->render()->getComputedStyle($view->getById('target'))['opacity'] ?? null, $kind);
                self::assertFalse($view->getSession()->isAnimating());
                self::assertNull(new \ReflectionProperty($view->getRoot(), 'scheduledTickId')->getValue($view->getRoot()));
            } finally {
                $view?->unmount();
                $tui->stop();
            }
        }
    }

    #[DataProvider('profiles')]
    public function testNamedAndViewTimelinesPreserveNativeScrollOffsets(Density $density, int $scale)
    {
        foreach (['view()' => ['0.4', '0.6'], '--subject' => ['0.4', '0.6'], '--page' => ['.2', '0.5'], 'view(block 2 2)' => ['.2', '0.5']] as $timeline => $expected) {
            $tui = new Tui(null, new VirtualTerminal(50, 20));
            $view = null;
            try {
                $prefix = 'view(block 2 2)' === $timeline ? '<div>One</div><div>Two</div><div>Three</div>' : '<div>Before</div>';
                $html = '<style>@keyframes fade{from{opacity:.2}to{opacity:.8}}#wrap{timeline-scope:--subject,--page}#box{height:2;overflow:auto;scroll-timeline:--page block}#target{view-timeline:--subject block;opacity:0;animation:fade linear both;animation-timeline:'.$timeline.'}</style><div id="wrap"><div id="box">'.$prefix.'<div id="target">Subject</div><div>After</div><div>End</div></div></div>';
                $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
                $view->getRoot()->setMediaContext(new MediaContext(50, 20)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
                $view->mount($tui);
                $tui->start();
                $tui->processRender();
                self::assertEqualsWithDelta((float) $expected[0], (float) $view->getSession()->render()->getComputedStyle($view->getById('target'))['opacity'], 1e-12, $timeline);
                $view->getSession()->scroll($view->getById('box'), 0, 16 * $scale);
                $tui->requestRender();
                $tui->processRender();
                self::assertEqualsWithDelta((float) $expected[1], (float) $view->getSession()->render()->getComputedStyle($view->getById('target'))['opacity'], 1e-12, $timeline);
                self::assertFalse($view->getSession()->isAnimating());
                self::assertNull(new \ReflectionProperty($view->getRoot(), 'scheduledTickId')->getValue($view->getRoot()));
            } finally {
                $view?->unmount();
                $tui->stop();
            }
        }
    }

    #[DataProvider('profiles')]
    public function testAZeroHeightScrollportKeepsTheNativeStartOfItsViewTimeline(Density $density, int $scale)
    {
        $tui = new Tui(null, new VirtualTerminal(50, 20));
        $view = null;
        try {
            $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>@keyframes fade{from{opacity:.2}to{opacity:.8}}#box{height:0;overflow:auto}#target{opacity:0;animation:fade linear both;animation-timeline:view()}</style><div id="box"><div id="target">Subject</div><div>End</div></div>');
            $view->getRoot()->setMediaContext(new MediaContext(50, 20)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
            $view->mount($tui);
            $tui->start();
            $tui->processRender();
            self::assertSame('.2', $view->getSession()->render()->getComputedStyle($view->getById('target'))['opacity'] ?? null);
            self::assertFalse($view->getSession()->isAnimating());
            self::assertNull(new \ReflectionProperty($view->getRoot(), 'scheduledTickId')->getValue($view->getRoot()));
        } finally {
            $view?->unmount();
            $tui->stop();
        }
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }
}
