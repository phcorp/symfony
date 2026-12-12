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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class ImageSourceLifecycleTest extends TestCase
{
    public function testUnmountDetachesTheNativeContextAndRemountPreservesTheSource()
    {
        $png = 'data:image/png;base64,'.base64_encode(file_get_contents(__DIR__.'/../Fixtures/Compat/quadrants.png'));
        $view = (new HtmlBuilder())->build('<p id="p">Before <a href="/x"><img src="'.$png.'" alt="image"></a> After</p>');
        $owner = $view->querySelector('#p');
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $widget = $view->getRoot();
        $renderer = new Renderer();
        $tui = new Tui(null, new VirtualTerminal(40, 20), null, null, $renderer);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $before = $renderer->renderWidgetLines($widget, new RenderContext(40, 20))->toArray();
            $result = $view->getSession()->render();
            $weak = \WeakReference::create($result);
            $operations = $result->getDisplayList()->getOperations();
            self::assertNotNull($widget->getContext());
            $parent = $widget->getParent();
            self::assertInstanceOf(\Symfony\Component\Tui\Widget\ParentInterface::class, $parent);
            self::assertSame([$widget], $parent->all());
            $view->unmount();
            self::assertNull($widget->getContext());
            self::assertNull($widget->getParent());
            self::assertSame($owner, $view->querySelector('#p'));
            self::assertSame($widget, $view->getRoot());
            $view->mount($tui);
            $after = $renderer->renderWidgetLines($widget, new RenderContext(40, 20))->toArray();
            $next = $view->getSession()->render();
            self::assertSame($parent, $widget->getParent());
            self::assertSame([$widget], $parent->all());
            self::assertNotSame($result, $next);
            self::assertSame($operations, $next->getDisplayList()->getOperations());
            self::assertSame($before, $after);
            self::assertSame($document, $view->getDocument());
            self::assertSame($source, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
        unset($parent, $result, $next, $view, $owner, $document, $widget, $renderer, $tui);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }
}
