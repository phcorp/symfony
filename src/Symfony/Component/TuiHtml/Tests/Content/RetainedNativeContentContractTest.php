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
use Symfony\Component\HtmlRenderer\Content\ContentLayout;
use Symfony\Component\HtmlRenderer\Content\IntrinsicSize;
use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\Figlet\FontRegistry;
use Symfony\Component\TuiHtml\Content\NativeContentAdapter;
use Symfony\Component\TuiHtml\Content\NativeContentRegistry;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedNativeContentContractTest extends TestCase
{
    public function testTransparentNativeContentKeepsItsIntrinsicAndWidthDependentLayout()
    {
        $widget = new class extends AbstractWidget {
            public int $renders = 0;

            public function render(RenderContext $context): array
            {
                ++$this->renders;

                return [' '];
            }
        };
        $adapter = $this->adapter($widget);
        $this->assertSame(0, $widget->renders);
        $intrinsic = $adapter->getIntrinsicSize();
        $this->assertSame(8.0, $intrinsic->preferredWidth);
        $this->assertSame(16.0, $intrinsic->height);
        $this->assertSame($intrinsic, $adapter->getIntrinsicSize());
        $this->assertSame(1, $widget->renders);
        foreach ([8.0, 16.0, 40.0] as $width) {
            $content = $adapter->layout($width, 100);
            $this->assertSame(16.0, $content->height);
            $this->assertEquals($content, $adapter->layout($width, 100));
        }
        $this->assertSame(4, $widget->renders);
    }

    public function testCorePlacementRejectsARevisionChangedAfterNativeContentWasCached()
    {
        $widget = new class extends AbstractWidget {
            public function render(RenderContext $context): array
            {
                return [str_repeat('▀', 8)];
            }
        };
        $adapter = $this->adapter($widget);
        $this->assertSame(64.0, $adapter->getIntrinsicSize()->preferredWidth);
        $this->assertSame(16.0, $adapter->layout(64, 100)->height);
        $widget->invalidate();
        $child = new Box(null, 'inline-block', ['overflow-wrap' => 'anywhere'], [], null, null, null, null, null, null, null, $adapter);
        $box = new Box(null, 'block', [], [$child]);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Native content changed after preparation');
        new LayoutEngine(new TerminalTextMeasurer())->layout($box, 40, 100);
    }

    public function testPostRenderMutationCannotPublishPreparedNativeContent()
    {
        $widget = new class extends AbstractWidget {
            public function render(RenderContext $context): array
            {
                return ['Body'];
            }

            public function postRender(array $lines, RenderContext $context): array
            {
                $this->invalidate();

                return $lines;
            }
        };
        $adapter = $this->adapter($widget);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Native content changed after preparation');
        $adapter->layout(160, 160);
    }

    public function testDisposalReleasesAnActualNativeLeafCallbackAndRejectsPreparedReuse()
    {
        $owner = new \stdClass();
        $owner->text = 'Body';
        $reference = \WeakReference::create($owner);
        $widget = new class(static fn () => [$owner->text]) extends AbstractWidget {
            public function __construct(private readonly \Closure $content)
            {
            }

            public function render(RenderContext $context): array
            {
                return ($this->content)();
            }
        };
        $element = \Dom\HTMLDocument::createEmpty()->createElement('app-native');
        $registry = new NativeContentRegistry();
        $registry->register($element, $widget);
        $registry->prepare();
        $adapter = $registry->resolve($element, []);
        $content = $adapter->layout(160, 160);
        $this->assertSame('Body'.str_repeat(' ', 16), implode('', array_column($content->displayList->getOperations(), 'text')));
        unset($owner, $widget);
        $this->assertNotNull($reference->get());
        $registry->unregister($element);
        gc_collect_cycles();
        $this->assertNull($reference->get());
        $this->expectException(\LogicException::class);
        $adapter->layout(160, 160);
    }

    public function testOriginalPortableCellMetadataSurvivesCoreContentPlacement()
    {
        $operations = [
            ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0, 'color' => '#0000ff'],
            ['type' => 'push-opacity', 'opacity' => .5],
            [
                'type' => 'text',
                'x' => 0.0,
                'y' => 0.0,
                'width' => 8.0,
                'height' => 16.0,
                'text' => '▀',
                'color' => '#ff0000',
                'href' => 'https://example.org',
                'link-id' => 'native-id',
                'reverse' => true,
                'font-size' => 16.0,
                'font-weight' => 700,
                'font-style' => 'italic',
                'text-decoration-line' => 'underline',
                'text-decoration-style' => 'double',
            ],
            ['type' => 'pop-opacity'],
        ];
        $provider = new class($operations) implements ReplacedContentInterface {
            public int $layouts = 0;

            public function __construct(private readonly array $operations)
            {
            }

            public function getIntrinsicSize(): IntrinsicSize
            {
                return new IntrinsicSize(8, 8, 16);
            }

            public function layout(float $width, float $availableHeight): ContentLayout
            {
                ++$this->layouts;

                return new ContentLayout(16, new DisplayList($this->operations));
            }
        };
        $this->assertSame(8.0, $provider->getIntrinsicSize()->preferredWidth);
        $this->assertSame(0, $provider->layouts);
        $box = new Box(null, 'inline-block', [], [], null, null, null, null, null, null, null, $provider);
        $metrics = new TerminalTextMeasurer();
        $fragment = new LayoutEngine($metrics)->layout($box, 8, 16);
        $paint = new Painter($metrics)->paint($fragment)->getOperations();
        $this->assertSame(1, $provider->layouts);
        $this->assertSame([['type' => 'push-clip', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0, 'clip-x' => true, 'clip-y' => true], ['type' => 'push-transform', 'matrix' => [1.0, 0.0, 0.0, 1.0, 0.0, 0.0]], ...$operations, ['type' => 'pop-transform'], ['type' => 'pop-clip']], $paint);
        $lines = new DisplayListRenderer($metrics, new MediaContext()->withForcedColors(false))->render(new DisplayList($paint), 1, 1);
        $this->assertSame('▀', AnsiUtils::stripAnsiCodes($lines[0]));
        $this->assertStringContainsString('https://example.org', $lines[0]);
    }

    public function testNativeOutputRowBudgetRejectsOversizedActualLeafOutput()
    {
        $widget = new class extends AbstractWidget {
            public function render(RenderContext $context): array
            {
                return array_fill(0, 100001, '');
            }
        };
        $adapter = $this->adapter($widget);
        $this->expectException(\LengthException::class);
        $this->expectExceptionMessage('Native content exceeds the rendering budget.');
        $adapter->layout(8, 16);
    }

    public function testNativeOutputByteBudgetIncludesActualPostRenderOutput()
    {
        $widget = new class extends AbstractWidget {
            public function render(RenderContext $context): array
            {
                return ['Body'];
            }

            public function postRender(array $lines, RenderContext $context): array
            {
                return [str_repeat('X', 8 * 1024 * 1024 + 1)];
            }
        };
        $adapter = $this->adapter($widget);
        $this->expectException(\LengthException::class);
        $this->expectExceptionMessage('Native content exceeds the rendering budget.');
        $adapter->layout(8, 16);
    }

    private function adapter(AbstractWidget $widget): NativeContentAdapter
    {
        return new NativeContentAdapter(\WeakReference::create($widget), $widget->getRenderRevision(), [], new TerminalTextMeasurer(), new FontRegistry(), new MediaContext(), new Style(), new Renderer());
    }
}
