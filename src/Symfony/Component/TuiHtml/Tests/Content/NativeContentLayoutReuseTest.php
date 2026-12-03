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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\Figlet\FontRegistry;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Content\NativeContentAdapter;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NativeContentLayoutReuseTest extends TestCase
{
    public static function provideDensities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    #[DataProvider('provideDensities')]
    public function testRetainedAllocationsReuseImmutableDrawingWithoutRetainingOwners(Density $density)
    {
        $widget = new class('Before') extends TextWidget {
            public int $renders = 0;

            public function render(RenderContext $context): array
            {
                ++$this->renders;

                return parent::render($context);
            }
        };
        $adapter = new NativeContentAdapter(\WeakReference::create($widget), $widget->getRenderRevision(), [], new TerminalTextMeasurer(), new FontRegistry(), (new MediaContext(20, 10))->withDensity($density), new Style(), new Renderer());
        $natural = $adapter->layout(160, 16);
        $four = $adapter->layout(160, 64);
        $six = $adapter->layout(160, 96);
        self::assertSame(3, $widget->renders);
        self::assertSame($four, $adapter->layout(160, 64));
        self::assertSame($six->displayList, $adapter->layout(160, 96)->displayList);
        self::assertSame($natural, $adapter->layout(160, 16));
        self::assertSame(3, $widget->renders);
        self::assertNotSame($four, $adapter->layout(80, 64));
        self::assertSame(4, $widget->renders);
        $weak = \WeakReference::create($six);
        unset($six);
        gc_collect_cycles();
        self::assertNull($weak->get());
        $owner = \WeakReference::create($widget);
        unset($widget);
        gc_collect_cycles();
        self::assertNull($owner->get());
        $this->expectException(\LogicException::class);
        $adapter->layout(160, 64);
    }

    #[DataProvider('provideDensities')]
    public function testDocumentAllocationsKeepTheViewportAndNativeCacheIndependent(Density $density)
    {
        $metrics = new TerminalTextMeasurer();
        $registry = new \Symfony\Component\TuiHtml\Content\NativeContentRegistry(new TerminalTextMeasurer(), new FontRegistry(), (new MediaContext(20, 10))->withDensity($density));
        $native = new class('Before') extends TextWidget {
            public array $calls = [];

            public function render(RenderContext $context): array
            {
                $this->calls[] = [$context->getColumns(), $context->getRows()];

                return parent::render($context);
            }
        };
        $context = new \Symfony\Component\HtmlRenderer\RenderingContext(160, 160, $metrics, null, null, null, [], null, [], null, $registry->resolve(...));
        $session = new \Symfony\Component\HtmlRenderer\HtmlRenderer()->createSession('<!doctype html><style>body{margin:0}#parent{display:flex;flex-direction:column;width:160px}app-native{display:block;flex:1 0 auto;width:100%;background:red}#viewport{position:absolute;top:0;left:0;height:100vh;width:1px}</style><div id="parent"><app-native id="native"></app-native></div><div id="viewport"></div>', $context);
        $document = $session->getDocument();
        $element = $document->getElementById('native');
        $registry->register($element, $native);
        $layouts = [];
        foreach ([16, 64, 96, 16] as $index => $height) {
            $document->getElementById('parent')->setAttribute('style', 16 === $height ? '' : 'height:'.$height.'px');
            $registry->prepare();
            $session->invalidate();
            $result = $session->render();
            self::assertSame(160.0, $session->getContext()->height);
            self::assertSame(160.0, $result->getBounds($document->getElementById('viewport'))[0]->height);
            self::assertSame((float) $height, $result->getBounds($element)[0]->height);
            self::assertSame($element, $result->hitTest(8, $height - 1));
            self::assertNotSame($element, $result->hitTest(8, $height + 1));
            self::assertSame([['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 160.0, 'height' => (float) $height, 'color' => 'red']], array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'rectangle' === $operation['type'] && 'red' === ($operation['color'] ?? null))));
            $walk = static function (\Symfony\Component\HtmlRenderer\Layout\Fragment $fragment) use (&$walk, &$layouts, $index, $element): void {
                if ($fragment->node === $element && null !== $fragment->content) {
                    $layouts[$index] = $fragment->content;
                }
                foreach ($fragment->children as $child) {
                    $walk($child);
                }
            };
            $paint = new \Symfony\Component\TuiHtml\Render\DisplayListRenderer($metrics, (new MediaContext(20, 10))->withDensity($density));
            $lines = $paint->render($result->getDisplayList(), 20, 10);
            self::assertSame(intdiv($height, 16), $paint->getPaintedRows());
            self::assertStringContainsString('Before', \Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes($lines[0]));
            $walk($result->getLayout());
            unset($walk);
            self::assertArrayHasKey($index, $layouts);
            self::assertSame('Before'.str_repeat(' ', 14), implode('', array_column(array_filter($layouts[$index]->displayList->getOperations(), static fn (array $operation) => 'text' === $operation['type']), 'text')));
        }
        self::assertSame([[4096, 1000], [20, 10], [20, 1], [20, 4], [20, 6]], $native->calls);
        self::assertSame($layouts[0], $layouts[3]);
    }

    #[DataProvider('provideDensities')]
    public function testAllocationReuseIsBoundedEvenWhenCallersRetainEveryResult(Density $density)
    {
        $widget = new TextWidget('Before');
        $adapter = new NativeContentAdapter(\WeakReference::create($widget), $widget->getRenderRevision(), [], new TerminalTextMeasurer(), new FontRegistry(), (new MediaContext(20, 10))->withDensity($density), new Style(), new Renderer());
        $held = [];
        foreach (range(1, 9) as $rows) {
            $held[] = $adapter->layout(160, $rows * 16);
        }
        self::assertCount(9, $held);
        self::assertNotSame($held[0], $adapter->layout(160, 16));
        self::assertSame($held[8], $adapter->layout(160, 144));
    }

    #[DataProvider('provideDensities')]
    public function testPreparingChangedTextAndNativePaddingProducesFreshDrawing(Density $density)
    {
        $document = \Dom\HTMLDocument::createEmpty();
        $element = $document->createElement('app-native');
        $widget = new TextWidget('Before');
        $registry = new \Symfony\Component\TuiHtml\Content\NativeContentRegistry(new TerminalTextMeasurer(), new FontRegistry(), (new MediaContext(20, 10))->withDensity($density));
        $registry->register($element, $widget);
        $registry->prepare();
        $before = $registry->resolve($element, [])->layout(160, 64);
        $widget->setText('After');
        $registry->prepare();
        $provider = $registry->resolve($element, []);
        $after = $provider->layout(160, 64);
        self::assertNotSame($before, $after);
        self::assertSame($after, $provider->layout(160, 64));
        self::assertSame('After'.str_repeat(' ', 15), implode('', array_column(array_filter($after->displayList->getOperations(), static fn (array $operation) => 'text' === $operation['type']), 'text')));
        $widget->setStyle(new Style()->withPadding(new \Symfony\Component\Tui\Style\Padding(1, 1, 1, 1)));
        $registry->prepare();
        $padded = $registry->resolve($element, [])->layout(160, 64);
        self::assertNotSame($after, $padded);
        self::assertSame(48.0, $padded->height);
    }

    #[DataProvider('provideDensities')]
    public function testRetainedAllocationCannotBypassRevisionChecks(Density $density)
    {
        $widget = new TextWidget('Before');
        $adapter = new NativeContentAdapter(\WeakReference::create($widget), $widget->getRenderRevision(), [], new TerminalTextMeasurer(), new FontRegistry(), (new MediaContext(20, 10))->withDensity($density), new Style(), new Renderer());
        $content = $adapter->layout(160, 64);
        $widget->setText('After');
        $this->expectException(\LogicException::class);
        $adapter->layout(160, 64);
    }
}
