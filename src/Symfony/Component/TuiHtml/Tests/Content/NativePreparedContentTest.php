<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Content;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\Figlet\FontRegistry;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Content\NativeContentAdapter;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NativePreparedContentTest extends TestCase
{
    public function testActualNativeAnsiLeafExportsPortableText()
    {
        $widget = new TextWidget("S\x1b[31mummary\x1b[0m");
        $adapter = $this->adapter($widget);
        $content = $adapter->layout(80, 160);
        self::assertGreaterThan(0.0, $content->height);
        $text = '';
        foreach ($content->displayList as $operation) {
            if ('text' === $operation['type']) {
                self::assertStringNotContainsString("\x1b", $operation['text']);
                $text .= $operation['text'];
            }
        }
        self::assertStringContainsString('Summary', $text);
        self::assertStringNotContainsString('BODY', $text);
    }

    public function testPreparedContentDoesNotRetainItsNativeWidget()
    {
        $widget = new TextWidget('Summary');
        $weak = \WeakReference::create($widget);
        $adapter = $this->adapter($widget);
        $adapter->getIntrinsicSize();
        $adapter->layout(80, 160);
        unset($widget);
        gc_collect_cycles();
        self::assertNull($weak->get());
        try {
            $adapter->layout(80, 160);
            self::fail('Prepared content cannot reuse cached output after its owner is gone.');
        } catch (\LogicException $error) {
            self::assertSame('Native content changed after preparation; prepare and render the document again.', $error->getMessage());
        }
        unset($adapter);
    }

    public function testClosedCoreDetailsKeepTheirSourceAndDoNotRenderTheNativeBody()
    {
        $html = '<details id="details"><summary>Summary</summary><p id="body-text">Body</p></details>';
        $view = (new HtmlBuilder())->build($html);
        $details = $view->getById('details');
        $body = $view->getById('body-text');
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $native = new class('BODY') extends TextWidget {
            public int $renders = 0;

            public function render(RenderContext $context): array
            {
                ++$this->renders;

                return parent::render($context);
            }
        };
        $view->getNativeContentRegistry()->register($body, $native);
        $view->getRoot()->setMediaContext(new MediaContext(30, 8));
        $terminal = new VirtualTerminal(30, 8);
        $screen = new ScreenBuffer(30, 8);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            self::assertSame(0, $native->renders);
            $screen->write($terminal->consumeOutput());
            self::assertStringContainsString('Summary', $screen->getScreen());
            self::assertStringNotContainsString('BODY', $screen->getScreen());
            self::assertSame([], $view->getSession()->render()->getBounds($body));
            self::assertSame($view->getRoot(), $native->getParent());
            self::assertNotNull($native->getContext());
            $details->setAttribute('open', '');
            $view->getSession()->invalidate();
            $tui->processRender();
            self::assertGreaterThan(0, $native->renders);
            $screen->write($terminal->consumeOutput());
            self::assertSame(1, substr_count($screen->getScreen(), 'BODY'));
            self::assertSame(1, substr_count($screen->getScreen(), 'Summary'));
            self::assertLessThan(strpos($screen->getScreen(), 'BODY'), strpos($screen->getScreen(), 'Summary'));
            self::assertNotEmpty($view->getSession()->render()->getBounds($body));
            self::assertSame($body, $view->getById('body-text'));
            self::assertSame($details, $body->parentNode);
            self::assertSame($document, $body->ownerDocument);
            $renders = $native->renders;
            $details->removeAttribute('open');
            $view->getSession()->invalidate();
            $tui->processRender();
            self::assertSame($renders, $native->renders);
            $screen->write($terminal->consumeOutput());
            self::assertStringNotContainsString('BODY', $screen->getScreen());
            self::assertSame([], $view->getSession()->render()->getBounds($body));
            self::assertSame($body, $view->getById('body-text'));
            self::assertSame($view->getRoot(), $native->getParent());
            self::assertSame($source, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
        self::assertNull($native->getContext());
        self::assertNull($native->getParent());
    }

    private function adapter(TextWidget $widget): NativeContentAdapter
    {
        return new NativeContentAdapter(\WeakReference::create($widget), $widget->getRenderRevision(), [], new TerminalTextMeasurer(), new FontRegistry(), new MediaContext(), new Style(), new Renderer());
    }
}
