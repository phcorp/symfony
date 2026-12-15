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

final class RetainedNativeMarkupTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testOriginalLoaderMarkupCreatesTheActualNativeLeaf(Density $density)
    {
        foreach (['<tui-loader>Loading <b>files</b></tui-loader>' => true, '<tui-loader stopped>Idle</tui-loader>' => false] as $html => $running) {
            $view = new HtmlBuilder()->build($html);
            $view->getRoot()->setDensity($density);
            $element = $view->querySelector('tui-loader');
            $source = $view->getDocument()->saveHtml();
            $output = $view->getRoot()->render(new RenderContext(30, 4));
            $loader = $view->getNativeContentRegistry()->getWidget($element);
            self::assertInstanceOf(LoaderWidget::class, $loader);
            self::assertSame($running, $loader->isRunning());
            self::assertStringStartsWith($running ? 'Loading ' : 'Idle', $loader->getMessage());
            if ($running) {
                self::assertStringContainsString('files', AnsiUtils::stripAnsiCodes(implode("\n", $output)));
            } else {
                self::assertSame([], $output);
            }
            self::assertSame($source, $view->getDocument()->saveHtml());
            self::assertSame($element, $view->querySelector('tui-loader'));
        }
    }

    #[DataProvider('provideDensities')]
    public function testOriginalMarkdownKeepsItsDedentedNativeText(Density $density)
    {
        $view = new HtmlBuilder()->build("<tui-markdown>\n    # Title\n\n      code\n    text\n</tui-markdown>");
        $view->getRoot()->setDensity($density);
        $element = $view->querySelector('tui-markdown');
        $source = $view->getDocument()->saveHtml();
        $output = $view->getRoot()->render(new RenderContext(30, 8));
        $markdown = $view->getNativeContentRegistry()->getWidget($element);
        self::assertInstanceOf(MarkdownWidget::class, $markdown);
        self::assertSame("# Title\n\n  code\ntext", $markdown->getText());
        self::assertStringContainsString('Title', AnsiUtils::stripAnsiCodes(implode("\n", $output)));
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('provideDensities')]
    public function testOriginalTruncateAttributeClipsPaintWithoutChangingSource(Density $density)
    {
        $view = new HtmlBuilder()->build('<tui-text truncate>long</tui-text>');
        $view->getRoot()->setDensity($density);
        $element = $view->querySelector('tui-text');
        $source = $view->getDocument()->saveHtml();
        $output = $view->getRoot()->render(new RenderContext(3, 2));
        $result = $view->getSession()->render();
        $style = $result->getComputedStyle($element);
        self::assertSame('ellipsis', $style['text-overflow']);
        self::assertSame('hidden', $style['overflow-x']);
        self::assertSame('pre', $style['white-space']);
        self::assertSame('lo…', trim(AnsiUtils::stripAnsiCodes(implode("\n", $output))));
        self::assertContains('long', array_column($result->getDisplayList()->getOperations(), 'text'));
        self::assertSame('long', $element->textContent);
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    public static function provideDensities(): iterable
    {
        yield [Density::Regular];
        yield [Density::Condensed];
    }
}
