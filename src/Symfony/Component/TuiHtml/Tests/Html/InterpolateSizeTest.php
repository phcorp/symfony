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

class InterpolateSizeTest extends TestCase
{
    private float $now = 1000.0;

    #[DataProvider('profiles')]
    public function testAHeightTransitionsToAuto(Density $density, int $scale)
    {
        $this->assertSame([0, 3, 6, 6], $this->heights($density, $scale, '.box { interpolate-size: allow-keywords }', 'auto'));
    }

    #[DataProvider('profiles')]
    public function testInterpolateSizeIsInherited(Density $density, int $scale)
    {
        $this->assertSame([0, 3, 6, 6], $this->heights($density, $scale, 'body, div { interpolate-size: allow-keywords }', 'auto'));
    }

    #[DataProvider('profiles')]
    public function testWithoutInterpolateSizeTheChangeIsAtOnce(Density $density, int $scale)
    {
        $this->assertSame([0, 6, 6, 6], $this->heights($density, $scale, '', 'auto'));
    }

    #[DataProvider('profiles')]
    public function testCalcSizeTransitionsWithoutInterpolateSize(Density $density, int $scale)
    {
        $this->assertSame([0, 4, 8, 6], $this->heights($density, $scale, '', 'calc-size(auto, size + 2)'), 'Its own end, auto once it is done.');
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private function heights(Density $density, int $scale, string $css, string $open): array
    {
        $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>
            .box { height: 0; overflow: hidden; transition: height 1s linear }
            .box:hover { height: '.$open.' }
            '.$css.'
            </style><div class="box" id="box"><p>1</p><p>2</p><p>3</p><p>4</p><p>5</p><p>6</p></div><p>after</p>');
        $tui = new Tui(null, new VirtualTerminal(20, 20));
        $view->getRoot()->setMediaContext(new MediaContext(20, 20)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        new \ReflectionProperty($view->getRoot(), 'clock')->setValue($view->getRoot(), fn (): float => $this->now);
        $view->mount($tui);
        try {
            $tui->start();
            $box = $view->getById('box');
            $rows = static function () use ($view, $box, $scale): int {
                $bounds = $view->getSession()->render()->getBounds($box);
                self::assertCount(1, $bounds);

                return (int) ceil($bounds[0]->height / (16 * $scale));
            };
            $render = static function () use ($tui) {
                $tui->requestRender();
                $tui->processRender();
            };
            $render();
            $heights = [$rows()];
            // Preserve the original synthetic hover on a box whose initial height is zero.
            new \ReflectionMethod($view->getSession(), 'updatePointer')->invoke($view->getSession(), $box);
            $render();
            $this->now += 0.5;
            new \ReflectionMethod($view->getRoot(), 'onScheduledTick')->invoke($view->getRoot());
            $render();
            $heights[] = $rows();
            $this->now += 0.49;
            new \ReflectionMethod($view->getRoot(), 'onScheduledTick')->invoke($view->getRoot());
            $render();
            $heights[] = $rows();
            ++$this->now;
            new \ReflectionMethod($view->getRoot(), 'onScheduledTick')->invoke($view->getRoot());
            $render();
            $heights[] = $rows();

            return $heights;
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
