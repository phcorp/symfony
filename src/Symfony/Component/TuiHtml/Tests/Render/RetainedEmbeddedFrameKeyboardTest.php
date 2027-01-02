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
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;

final class RetainedEmbeddedFrameKeyboardTest extends TestCase
{
    use DensitiesTrait;

    #[DataProvider('densities')]
    public function testNestedFieldsKeepInputEventsAccessKeysAndRemount(Density $density)
    {
        $view = (new HtmlBuilder())->build('<input id="outer"><iframe style="width:20ch;height:5lh" srcdoc="&lt;input id=inner accesskey=k&gt;"></iframe>');
        $view->getRoot()->setMediaContext((new MediaContext())->withDensity($density));
        $parent = $view->getSession();
        $frame = $view->querySelector('iframe');
        $child = $parent->getEmbeddedSession($frame);
        $field = $child->getDocument()->getElementById('inner');
        $outer = $view->querySelector('#outer');
        $source = $view->getDocument()->saveHtml();
        $childSource = $child->getDocument()->saveHtml();
        $changes = [];
        $child->on('input', static function ($event) use (&$changes): void { $changes[] = $event->target; });
        $tui = new Tui(null, new VirtualTerminal(40, 15));
        for ($mount = 0; $mount < 2; ++$mount) {
            $view->mount($tui);
            $tui->start();
            try {
                $tui->processRender();
                $tui->setFocus($view->getRoot());
                $parent->focus($outer, true);
                $tui->handleInput("\t");
                $this->assertSame($view->getRoot(), $tui->getFocus());
                $this->assertSame($child, $parent->getFocusedSession());
                $this->assertSame($field, $child->getFocusedElement());
                $tui->handleInput('x');
                $tui->processRender();
                $this->assertNotSame([], $child->render()->getBounds($field));
                $this->assertSame($field, $changes[$mount]);
                $this->assertCount($mount + 1, $changes);
                $this->assertSame(str_repeat('x', $mount + 1), $child->getValue($field));
                $parent->focus($outer, true);
                $tui->handleInput("\x1bk");
                $this->assertSame($child, $parent->getFocusedSession());
                $this->assertSame($field, $child->getFocusedElement());
                $this->assertSame($view->getRoot(), $tui->getFocus());
                $this->assertSame($source, $view->getDocument()->saveHtml());
                $this->assertSame($childSource, $child->getDocument()->saveHtml());
            } finally {
                $view->unmount();
                $tui->stop();
            }
        }
    }
}
