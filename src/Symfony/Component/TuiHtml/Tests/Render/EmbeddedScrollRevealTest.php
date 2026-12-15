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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class EmbeddedScrollRevealTest extends TestCase
{
    #[DataProvider('densities')]
    public function testTheLeafTargetIsVisibleThroughEveryEmbeddingClip(Density $density)
    {
        $html = '<p style="margin:0">'.str_repeat('Line<br>', 12).'</p><input id="deep">';
        for ($depth = 0; $depth < 3; ++$depth) {
            $html = '<iframe id="frame" style="width:20ch;height:5lh;overflow:auto" srcdoc="'.htmlspecialchars($html).'"></iframe>';
        }
        $view = (new HtmlBuilder())->build($html);
        $view->getRoot()->setMediaContext((new MediaContext(60, 25))->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal(60, 25));
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            self::assertNotNull($tui->getWidgetRect($view->getRoot()));
            $leaf = $view->getSession();
            $sources = [];
            for ($depth = 0; $depth < 3; ++$depth) {
                $sources[] = [$leaf->getDocument(), $leaf->getDocument()->saveHtml()];
                $frame = $leaf->getDocument()->querySelector('iframe');
                self::assertNotSame([], $leaf->render()->getBounds($frame));
                $leaf = $leaf->getEmbeddedSession($frame);
                self::assertNotSame([], $leaf->render()->getBounds($leaf->getDocument()->documentElement));
            }
            $field = $leaf->getDocument()->getElementById('deep');
            $sources[] = [$leaf->getDocument(), $leaf->getDocument()->saveHtml()];
            $bounds = $leaf->render()->getBounds($field);
            self::assertNotSame([], $bounds);
            self::assertGreaterThan(0.0, $leaf->render()->getScrollGeometry($leaf->getDocument()->documentElement)->maxY);
            $leaf->scrollIntoView($field);
            $tui->processRender();
            $hits = [];
            for ($row = 0; $row < 25; ++$row) {
                for ($column = 0; $column < 60; ++$column) {
                    if (self::targetAt($view->getSession(), $column * 8.0, $row * 16.0) === $field) {
                        $hits[] = [$row, $column];
                    }
                }
            }
            self::assertNotSame([], $hits);
            self::assertGreaterThan(0.0, $leaf->getScroll($leaf->getDocument()->documentElement)[1]);
            $bounds = $leaf->render()->getBounds($field)[0];
            self::assertTrue($bounds->contains($bounds->x, $bounds->y));
            foreach ($sources as [$document,$source]) {
                self::assertSame($source, $document->saveHtml());
            }
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    private static function targetAt(\Symfony\Component\HtmlRenderer\RenderSession $session, float $x, float $y): ?\Dom\Element
    {
        $result = $session->render();
        $target = $result->hitTest($x, $y);
        if (null !== $target && 'iframe' === $target->localName && null !== $point = $result->getContentPoint($target, $x, $y)) {
            $child = $session->getEmbeddedSession($target);
            if (null !== $child) {
                return self::targetAt($child, $point[0], $point[1]);
            }
        }

        return $target;
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
