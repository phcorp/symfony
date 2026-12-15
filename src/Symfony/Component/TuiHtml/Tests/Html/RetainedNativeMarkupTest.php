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
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\LoaderWidget;
use Symfony\Component\Tui\Widget\MarkdownWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedNativeMarkupTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testOriginalLoaderMarkupCreatesTheActualNativeLeaf(Density $density)
    {
        foreach (['<tui-loader>Loading <b>files</b></tui-loader>' => true, '<tui-loader stopped>Idle</tui-loader>' => false] as $html => $running) {
            $view = new HtmlBuilder()->build($html);
            $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
            $element = $view->querySelector('tui-loader');
            $source = $view->getDocument()->saveHtml();
            $output = $view->getRoot()->render(new RenderContext(30, 4));
            $loader = $view->getNativeContentRegistry()->getWidget($element);
            $this->assertInstanceOf(LoaderWidget::class, $loader);
            $this->assertSame($running, $loader->isRunning());
            $this->assertStringStartsWith($running ? 'Loading ' : 'Idle', $loader->getMessage());
            if ($running) {
                $this->assertStringContainsString('files', AnsiUtils::stripAnsiCodes(implode("\n", $output)));
            } else {
                $this->assertSame([], $output);
            }
            $this->assertSame($source, $view->getDocument()->saveHtml());
            $this->assertSame($element, $view->querySelector('tui-loader'));
        }
    }

    #[DataProvider('provideDensities')]
    public function testOriginalMarkdownKeepsItsDedentedNativeText(Density $density)
    {
        $view = new HtmlBuilder()->build("<tui-markdown>\n    # Title\n\n      code\n    text\n</tui-markdown>");
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $element = $view->querySelector('tui-markdown');
        $source = $view->getDocument()->saveHtml();
        $output = $view->getRoot()->render(new RenderContext(30, 8));
        $markdown = $view->getNativeContentRegistry()->getWidget($element);
        $this->assertInstanceOf(MarkdownWidget::class, $markdown);
        $this->assertSame("# Title\n\n  code\ntext", $markdown->getText());
        $this->assertStringContainsString('Title', AnsiUtils::stripAnsiCodes(implode("\n", $output)));
        $this->assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('provideDensities')]
    public function testOriginalTruncateAttributeClipsPaintWithoutChangingSource(Density $density)
    {
        $view = new HtmlBuilder()->build('<tui-text truncate>long</tui-text>');
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $element = $view->querySelector('tui-text');
        $source = $view->getDocument()->saveHtml();
        $output = $view->getRoot()->render(new RenderContext(3, 2));
        $result = $view->getSession()->render();
        $style = $result->getComputedStyle($element);
        $this->assertSame('ellipsis', $style['text-overflow']);
        $this->assertSame('hidden', $style['overflow-x']);
        $this->assertSame('pre', $style['white-space']);
        $this->assertSame('lo…', trim(AnsiUtils::stripAnsiCodes(implode("\n", $output))));
        $this->assertContains('long', array_column($result->getDisplayList()->getOperations(), 'text'));
        $this->assertSame('long', $element->textContent);
        $this->assertSame($source, $view->getDocument()->saveHtml());
    }

    public static function provideDensities(): iterable
    {
        yield [Density::Regular];
        yield [Density::Condensed];
    }
}
