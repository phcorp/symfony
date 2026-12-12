<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TabsWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NativeDocumentScrollInteractionTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testMarkerClicksRevealTheirSourceTargetAndPreserveFocus(Density $density, int $scale)
    {
        $view = new HtmlBuilder()->build('<style>#s{height:6;overflow:auto;border:1px solid;width:20ch;scroll-marker-group:after}p{margin:0}p::scroll-marker{content:attr(data-label)}</style><div id="s"><p id="a" data-label="A">one<br>two<br>three</p><p id="b" data-label="B">four<br>five<br>six</p></div>');
        $view->getRoot()->setMediaContext(new MediaContext(40, 15)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $tui = new Tui(null, new VirtualTerminal(40, 15));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->setFocus(null);
            $tui->processRender();
            self::assertNull($tui->getFocus());
            $session = $view->getSession();
            $scroller = $view->getById('s');
            $found = null;
            for ($row = 0; $row < 15; ++$row) {
                for ($column = 0; $column < 40; ++$column) {
                    $control = $session->render()->getScrollControlAt($column * 8 * $scale, $row * 16 * $scale);
                    if (null !== $control && $scroller === $control['element'] && 'marker' === $control['action'] && $view->getById('b') === $control['target']) {
                        $found = [$row, $column];
                        break 2;
                    }
                }
            }
            self::assertNotNull($found);
            self::assertSame($view->getById('b'), $view->getRoot()->handlePointer(...[...$found, true]));
            $tui->processRender();
            self::assertGreaterThan(0, $session->getScroll($scroller)[1]);
            self::assertNull($tui->getFocus());
            self::assertNull($session->getFocusedElement());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testScrollButtonClicksPageTheirActualContainer(Density $density, int $scale)
    {
        foreach ([false, true] as $tabs) {
            $html = '<style>#s{height:6;overflow:auto;border:1px solid;width:20ch}#s::scroll-button(up){content:"Up"}#s::scroll-button(down){content:"Down"}</style><div id="s"><p>one</p><p>two</p><p>three</p><p>four</p><p>five</p></div>';
            if ($tabs) {
                $html = '<tui-tabs><section title="First">'.$html.'</section></tui-tabs>';
            }
            $view = new HtmlBuilder()->build($html);
            $view->getRoot()->setMediaContext(new MediaContext(40, 15)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
            $tui = new Tui(null, new VirtualTerminal(40, 15));
            if ($tabs) {
                $host = new TabsWidget();
                $tui->add($host);
                $view->getRoot()->setLabel('First');
                $view->mount($tui, $host);
            } else {
                $view->mount($tui);
            }
            try {
                $tui->start();
                $tui->setFocus(null);
                $tui->processRender();
                self::assertNull($tui->getFocus());
                $session = $view->getSession();
                $scroller = $view->getById('s');
                $found = null;
                for ($row = 0; $row < 15; ++$row) {
                    for ($column = 0; $column < 40; ++$column) {
                        $control = $session->render()->getScrollControlAt($column * 8 * $scale, $row * 16 * $scale);
                        if (null !== $control && $scroller === $control['element'] && 'down' === $control['action']) {
                            $found = [$row, $column];
                            break 2;
                        }
                    }
                }
                self::assertNotNull($found);
                $height = $session->render()->getScrollGeometry($scroller)->port->height / (16 * $scale);
                self::assertGreaterThan(0, $height);
                self::assertSame($scroller, $view->getRoot()->handlePointer(...[...$found, true]));
                self::assertSame((float) max(1, (int) floor(.85 * $height)), $session->getScroll($scroller)[1] / (16 * $scale));
                $tui->processRender();
                $control = $session->render()->getScrollControlAt($found[1] * 8 * $scale, $found[0] * 16 * $scale);
                self::assertSame($scroller, $control['element']);
                self::assertSame('down', $control['action']);
                self::assertNull($tui->getFocus());
            } finally {
                $view->unmount();
                $tui->stop();
            }
        }
    }

    #[DataProvider('profiles')]
    public function testRepeatedSmallScrollsRetainCommittedSnapHistory(Density $density, int $scale)
    {
        foreach ([false, true] as $tabs) {
            $html = '<style>#s{height:3;overflow:auto;scroll-snap-type:y mandatory}section.slide{height:3;scroll-snap-align:start}</style><div id="s"><section class="slide">one</section><section class="slide">two</section><section class="slide">three</section><section class="slide">four</section></div>';
            if ($tabs) {
                $html = '<tui-tabs><section title="First">'.$html.'</section></tui-tabs>';
            }
            $view = new HtmlBuilder()->build($html);
            $view->getRoot()->setMediaContext(new MediaContext(40, 15)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
            $tui = new Tui(null, new VirtualTerminal(40, 15));
            if ($tabs) {
                $host = new TabsWidget();
                $tui->add($host);
                $view->getRoot()->setLabel('First');
                $view->mount($tui, $host);
            } else {
                $view->mount($tui);
            }
            try {
                $tui->start();
                $tui->setFocus(null);
                $tui->processRender();
                self::assertNull($tui->getFocus());
                $session = $view->getSession();
                $scroller = $view->getById('s');
                foreach ([[1, 3], [1, 6], [-1, 3]] as [$delta, $expected]) {
                    $session->scroll($scroller, 0, $session->getScroll($scroller)[1] + $delta * 16 * $scale);
                    $tui->requestRender();
                    $tui->processRender();
                    self::assertSame((float) $expected, $session->getScroll($scroller)[1] / (16 * $scale));
                }
            } finally {
                $view->unmount();
                $tui->stop();
            }
        }
    }

    #[DataProvider('profiles')]
    public function testGeometryTrialsKeepFocusForegroundAndOneCommittedPseudoTransition(Density $density, int $scale)
    {
        $time = 0.0;
        $view = new HtmlBuilder()->build('<style>#s{height:6;overflow:auto;width:20ch}#s::scroll-button(up){content:"U";color:blue;transition:color 1s linear}#s::scroll-button(up):disabled{color:red}input:focus{font-weight:700}</style><div id="s">one<br>two<br>three<br>four<br>five<br>six<br>seven<br>eight</div><input id="field">');
        $root = $view->getRoot();
        $root->setMediaContext(new MediaContext(40, 15)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        new \ReflectionProperty($root, 'clock')->setValue($root, static function () use (&$time): float { return $time; });
        $session = $view->getSession();
        $field = $view->getById('field');
        $scroller = $view->getById('s');
        $renderer = new Renderer();
        $outer = new ContainerWidget();
        $outer->setStyle(new Style()->withColor('#123456'));
        $tui = new Tui(null, new VirtualTerminal(40, 15), null, null, $renderer);
        $tui->add($outer);
        $view->mount($tui, $outer);
        $color = static function () use ($session): string {
            foreach ($session->render()->getDisplayList()->getOperations() as $operation) {
                if ('text' === $operation['type'] && 'U' === $operation['text']) {
                    return ColorValue::stringify(ColorValue::parse($operation['color']));
                }
            }

            throw new \LogicException('The up control must be painted.');
        };
        try {
            $tui->start();
            $tui->setFocus($root);
            $session->focus($field);
            $renderer->renderFrame($outer, 40, 15);
            self::assertSame('#ff0000', $color());
            $result = $session->render();
            self::assertSame('700', $result->getComputedStyle($field)['font-weight']);
            self::assertSame('#123456', $result->getComputedStyle($scroller)['color']);
            $time = .5;
            $session->advance(.5);
            $session->scroll($scroller, 0, 16 * $scale);
            $renderer->renderFrame($outer, 40, 15);
            self::assertSame('#ff0000', $color());
            $tick = new \ReflectionProperty($root, 'scheduledTickId')->getValue($root);
            self::assertNotNull($tick);
            $timeline = new \ReflectionProperty($session, 'timeline')->getValue($session);
            $elements = new \ReflectionProperty($timeline, 'elements')->getValue($timeline);
            $transitions = $elements[$scroller]['roles']['scroll-button(up)']['transitions'];
            self::assertCount(1, $transitions);
            self::assertSame(.5, $transitions['color']['start']);
            for ($trial = 0; $trial < 3; ++$trial) {
                $renderer->renderFrame($outer, 40, 15);
                self::assertSame($tick, new \ReflectionProperty($root, 'scheduledTickId')->getValue($root));
                self::assertSame($transitions, new \ReflectionProperty($timeline, 'elements')->getValue($timeline)[$scroller]['roles']['scroll-button(up)']['transitions']);
            }
            $time = 1.0;
            $session->advance(.5);
            $root->invalidate();
            $renderer->renderFrame($outer, 40, 15);
            self::assertNotSame('#ff0000', $color());
            self::assertNotSame('#0000ff', $color());
            self::assertSame($tick, new \ReflectionProperty($root, 'scheduledTickId')->getValue($root));
            $time = 1.5;
            $session->advance(.5);
            $root->invalidate();
            $renderer->renderFrame($outer, 40, 15);
            self::assertSame('#0000ff', $color());
            self::assertNull(new \ReflectionProperty($root, 'scheduledTickId')->getValue($root));
            self::assertSame($field, $session->getFocusedElement());
            self::assertSame($root, $tui->getFocus());
        } finally {
            $view->unmount();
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
