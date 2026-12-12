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

final class RetainedEmbeddedFrameStateTest extends TestCase
{
    #[DataProvider('densities')]
    public function testNestedStylesAndAllocatedViewportStayIndependent(Density $density)
    {
        $html = '<style>p{color:red}</style><iframe id="frame" style="width:20ch;height:5lh" srcdoc="'.htmlspecialchars('<style>p{margin:0;color:blue}@media(width < 15ch){p{color:green}}</style><p id="inner">Child</p>').'"></iframe><p id="after">After</p>';
        $view = (new HtmlBuilder())->build($html);
        $view->getRoot()->setMediaContext((new MediaContext(40, 15))->withDensity($density));
        $terminal = new VirtualTerminal(40, 15);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $parent = $view->getSession();
            $frame = $view->querySelector('#frame');
            $after = $view->querySelector('#after');
            $child = $parent->getEmbeddedSession($frame);
            $inner = $child->getDocument()->getElementById('inner');
            $originalStyle = $frame->getAttribute('style');
            $source = $view->getDocument()->saveHtml();
            $childSource = $child->getDocument()->saveHtml();
            self::assertSame('blue', $child->render()->getComputedStyle($inner)['color']);
            self::assertNotSame([], $child->render()->getBounds($inner));
            self::assertNotSame([], $parent->render()->getBounds($after));
            self::assertSame([], $parent->render()->getComputedStyle($inner));
            self::assertSame('red', $parent->render()->getComputedStyle($after)['color']);
            self::assertNotNull($tui->getWidgetRect($view->getRoot()));
            $frame->setAttribute('style', $frame->getAttribute('style').';max-width:12ch');
            $parent->invalidate();
            $tui->processRender();
            $narrow = $child->render();
            self::assertSame('green', $narrow->getComputedStyle($inner)['color']);
            $revision = $view->getRoot()->getRenderRevision();
            $tui->requestRender();
            $tui->processRender();
            self::assertSame($revision, $view->getRoot()->getRenderRevision());
            self::assertSame($narrow, $child->render());
            self::assertSame($inner, $child->getDocument()->getElementById('inner'));
            $parent->focus($frame, true);
            self::assertSame($frame, $parent->getFocusedElement());
            $frame->setAttribute('style', $frame->getAttribute('style').';display:none');
            $parent->invalidate();
            $tui->processRender();
            self::assertSame([], $parent->render()->getBounds($frame));
            try {
                $parent->focus($frame, true);
                self::fail('A hidden frame cannot receive checked focus.');
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('The focused element must be connected, enabled and interactive in this document.', $exception->getMessage());
            }
            try {
                $child->focus($inner, true);
                self::fail('A hidden frame cannot expose its child as a checked focus target.');
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('The focused element must be connected, enabled and interactive in this document.', $exception->getMessage());
            }
            self::assertSame($frame, $view->querySelector('#frame'));
            $frame->setAttribute('style', $originalStyle);
            $parent->invalidate();
            $tui->processRender();
            self::assertSame('blue', $child->render()->getComputedStyle($inner)['color']);
            self::assertSame($child, $parent->getEmbeddedSession($frame));
            self::assertSame($source, $view->getDocument()->saveHtml());
            self::assertSame($childSource, $child->getDocument()->saveHtml());
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
