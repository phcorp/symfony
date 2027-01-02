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
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\LoaderWidget;
use Symfony\Component\Tui\Widget\MarkdownWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Tests\Fixtures\MissingPackages;

final class HtmlBuilderNativeLeafTest extends TestCase
{
    public function testLoader()
    {
        $view = (new HtmlBuilder())->build('<tui-loader>Loading <b>files</b></tui-loader>');
        $lines = $view->getRoot()->render(new RenderContext(30, 8));
        $element = $view->querySelector('tui-loader');
        $loader = $view->getNativeContentRegistry()->getWidget($element);
        $this->assertInstanceOf(LoaderWidget::class, $loader);
        $this->assertStringStartsWith('Loading ', $loader->getMessage());
        $this->assertSame('Loading files', $loader->getMessage());
        $this->assertTrue($loader->isRunning());
        $this->assertStringContainsString('Loading files', AnsiUtils::stripAnsiCodes(implode('', $lines)));
        $this->assertSame('<tui-loader>Loading <b>files</b></tui-loader>', $view->getDocument()->saveHtml($element));
        $stopped = (new HtmlBuilder())->build('<tui-loader stopped>Idle</tui-loader>');
        $stopped->getRoot()->render(new RenderContext(30, 8));
        $this->assertFalse($stopped->getNativeContentRegistry()->getWidget($stopped->querySelector('tui-loader'))->isRunning());
    }

    public function testMarkdownIsDedented()
    {
        $view = (new HtmlBuilder())->build("<tui-markdown>\n    # Title\n\n      code\n    text\n</tui-markdown>");
        $view->getRoot()->render(new RenderContext(30, 8));
        $markdown = $view->getNativeContentRegistry()->getWidget($view->querySelector('tui-markdown'));
        $this->assertInstanceOf(MarkdownWidget::class, $markdown);
        $this->assertSame("# Title\n\n  code\ntext", $markdown->getText());
    }

    public function testAutomaticSourceChangesKeepIdentityUntilConstructorStateChanges()
    {
        $view = (new HtmlBuilder())->build('<tui-loader>First</tui-loader>');
        $context = new RenderContext(30, 8);
        $view->getRoot()->render($context);
        $element = $view->querySelector('tui-loader');
        $registry = $view->getNativeContentRegistry();
        $first = $registry->getWidget($element);
        $view->getRoot()->render($context);
        $this->assertSame($first, $registry->getWidget($element));
        $element->textContent = 'Second';
        $view->getRoot()->render($context);
        $this->assertSame($first, $registry->getWidget($element));
        $this->assertSame('Second', $first->getMessage());
        $element->setAttribute('stopped', '');
        $view->getRoot()->render($context);
        $stopped = $registry->getWidget($element);
        $this->assertNotSame($first, $stopped);
        $this->assertFalse($stopped->isRunning());
        $element->remove();
        $view->getRoot()->render($context);
        $this->assertNull($registry->getWidget($element));
    }

    public function testExplicitNativeRegistrationWinsWithoutRepeatedPreparation()
    {
        $view = (new HtmlBuilder())->build('<tui-loader>Automatic</tui-loader>');
        $element = $view->querySelector('tui-loader');
        $widget = new class extends AbstractWidget {
            public int $preparations = 0;

            public function beforeRender(): void
            {
                ++$this->preparations;
            }

            public function render(RenderContext $context): array
            {
                return ['Explicit'];
            }
        };
        $view->getNativeContentRegistry()->register($element, $widget);
        $view->getRoot()->render(new RenderContext(30, 8));
        $this->assertSame($widget, $view->getNativeContentRegistry()->getWidget($element));
        $this->assertSame(1, $widget->preparations);
        $element->remove();
        $view->getRoot()->render(new RenderContext(30, 8));
        $this->assertSame($widget, $view->getNativeContentRegistry()->getWidget($element));
    }

    public function testUnbuiltAndOpaqueDescendantsDoNotCreateNativeLeaves()
    {
        $view = (new HtmlBuilder())->build('<tui-loader id="outer">Outer<tui-loader id="nested">Nested</tui-loader></tui-loader><div style="display:none"><tui-loader id="hidden">Hidden</tui-loader></div><details><summary>Closed</summary><tui-loader id="closed">Closed</tui-loader></details><svg><tui-loader id="foreign">Foreign</tui-loader></svg>');
        $view->getRoot()->render(new RenderContext(30, 12));
        $registry = $view->getNativeContentRegistry();
        $this->assertInstanceOf(LoaderWidget::class, $registry->getWidget($view->getById('outer')));
        foreach (['nested', 'hidden', 'closed', 'foreign'] as $id) {
            $this->assertNull($registry->getWidget($view->getById($id)));
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('provideMissingMarkdownPackage')]
    public function testMarkdownIsLiteralWithoutEitherOptionalPackage(string $namespace)
    {
        MissingPackages::hide($namespace);
        $view = (new HtmlBuilder())->build("<p>Intro</p><tui-markdown>\n  # Title\n  *text*\n</tui-markdown><tui-markdown>more</tui-markdown>");
        $lines = $view->getRoot()->render(new RenderContext(30, 12));
        $element = $view->querySelector('tui-markdown');
        $markdown = $view->getNativeContentRegistry()->getWidget($element);
        $this->assertInstanceOf(TextWidget::class, $markdown);
        $this->assertSame("# Title\n*text*", $markdown->getText());
        $text = AnsiUtils::stripAnsiCodes(implode('', $lines));
        $this->assertStringContainsString('# Title', $text);
        $this->assertStringContainsString('Intro', $text);
        $element->textContent = "\n  next\n";
        $view->getRoot()->render(new RenderContext(30, 12));
        $this->assertSame($markdown, $view->getNativeContentRegistry()->getWidget($element));
        $this->assertSame('next', $markdown->getText());
        $element->textContent = "safe\x1b]0;title\x07";
        $view->getRoot()->render(new RenderContext(30, 12));
        $this->assertSame('safe]0;title', $markdown->getText());
        $this->assertSame("safe\x1b]0;title\x07", $element->textContent);
    }

    public static function provideMissingMarkdownPackage(): iterable
    {
        yield 'CommonMark' => ['League\\CommonMark\\'];
        yield 'Highlight' => ['Tempest\\Highlight\\'];
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOrdinaryHtmlDoesNotLoadOptionalMarkdownPackages()
    {
        MissingPackages::hide('League\\', 'Tempest\\');
        $view = (new HtmlBuilder())->build('<p>Plain HTML</p><tui-markdown style="display:none">Unused</tui-markdown>');
        $view->getRoot()->render(new RenderContext(30, 8));
        $this->assertNull($view->getNativeContentRegistry()->getWidget($view->querySelector('tui-markdown')));
        $this->assertSame([], array_values(array_filter(get_declared_classes(), static fn (string $class): bool => str_starts_with($class, 'League\\') || str_starts_with($class, 'Tempest\\'))));
    }

    public function testMountedLoadersDetachTheirTimersInShadowAndEmbeddedScopes()
    {
        $view = (new HtmlBuilder())->build('<section><tui-loader id="slotted">Slotted</tui-loader><template shadowrootmode="open"><tui-loader id="shadow">Shadow</tui-loader><slot></slot></template></section><iframe srcdoc="&lt;tui-loader id=&quot;embedded&quot;&gt;Embedded&lt;/tui-loader&gt;"></iframe>');
        $tui = new Tui(null, new VirtualTerminal(40, 12));
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $registry = $view->getNativeContentRegistry();
            $owners = [];
            foreach ($view->getSession()->getComposedElements() as [$element]) {
                if (\in_array($element->id, ['slotted', 'shadow'], true)) {
                    $owners[] = $element;
                }
            }
            $frame = $view->querySelector('iframe');
            $child = $view->getSession()->getEmbeddedSession($frame);
            $this->assertNotNull($child);
            $owners[] = $child->getDocument()->querySelector('#embedded');
            $this->assertCount(3, $owners);
            $widgets = [];
            foreach ($owners as $element) {
                $widget = $registry->getWidget($element);
                $this->assertInstanceOf(LoaderWidget::class, $widget);
                $this->assertNotNull($widget->getContext());
                $widgets[] = $widget;
            }
            $scheduler = (new \ReflectionProperty(Tui::class, 'tickScheduler'))->getValue($tui);
            $this->assertNotNull($scheduler->getNextDelay());
            $view->querySelector('section')->remove();
            $frame->remove();
            $view->getSession()->invalidate();
            $tui->requestRender(true);
            $tui->processRender();
            foreach ($owners as $index => $element) {
                $this->assertTrue(null === $registry->getWidget($element), $element->id.' registration detached');
                $this->assertTrue(null === $widgets[$index]->getContext(), $element->id.' context detached');
                $this->assertTrue(null === $widgets[$index]->getParent(), $element->id.' parent detached');
            }
            $this->assertNull($scheduler->getNextDelay());
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    public function testNativeLeavesUseTheAvailableBlockWidthWithoutMovingCssSiblings()
    {
        $view = (new HtmlBuilder())->build('<tui-loader id="loader">One</tui-loader><p style="margin:0">After</p><tui-markdown id="markdown">Title</tui-markdown>');
        $view->getRoot()->render(new RenderContext(30, 8));
        $result = $view->getSession()->render();
        $loader = $result->getBounds($view->getById('loader'))[0];
        $this->assertSame(240.0, $loader->width);
        $this->assertSame(32.0, $loader->height);
        $this->assertSame(32.0, $result->getBounds($view->querySelector('p'))[0]->y);
        $this->assertSame(240.0, $result->getBounds($view->getById('markdown'))[0]->width);
    }

    #[DataProvider('provideAllocatedWidths')]
    public function testLeafSizingUsesHostConstraintsAndAuthoredWidths(int $columns, string $style, float $width)
    {
        $view = (new HtmlBuilder())->build('<div style="width:8ch;max-width:100%"><tui-loader id="loader" style="'.$style.'">Loading</tui-loader><tui-markdown id="markdown" style="'.$style.'">Text</tui-markdown></div>');
        $view->getRoot()->render(new RenderContext($columns, 12));
        foreach (['loader', 'markdown'] as $id) {
            $this->assertSame($width, $view->getSession()->render()->getBounds($view->getById($id))[0]->width);
        }
    }

    public static function provideAllocatedWidths(): iterable
    {
        yield 'parent width' => [30, '', 64.0];
        yield 'narrow host' => [5, '', 40.0];
        yield 'authored width' => [30, 'width:4ch', 32.0];
    }

    public function testMarkdownMutationRetainsItsNativeWidgetAndSource()
    {
        $view = (new HtmlBuilder())->build('<tui-markdown># First</tui-markdown>');
        $context = new RenderContext(30, 8);
        $view->getRoot()->render($context);
        $element = $view->querySelector('tui-markdown');
        $widget = $view->getNativeContentRegistry()->getWidget($element);
        $element->textContent = "\n  # Second\n";
        $view->getRoot()->render($context);
        $this->assertSame($widget, $view->getNativeContentRegistry()->getWidget($element));
        $this->assertSame('# Second', $widget->getText());
        $this->assertSame("\n  # Second\n", $element->textContent);
    }
}
