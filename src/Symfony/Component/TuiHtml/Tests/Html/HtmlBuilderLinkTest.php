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

use PHPUnit\Framework\TestCase;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class HtmlBuilderLinkTest extends TestCase
{
    public function testLinksResolveAgainstTheBaseWithoutRewritingSourceAttributes()
    {
        $view = (new HtmlBuilder())->build('<!DOCTYPE html><html><head><base href="https://symfony.com/doc/current/"><base href="https://example.com/"></head><body><p><a href="components/tui.html">a</a> <a href="../index.html">b</a> <a href="#top">c</a> <a href="mailto:a@b.c">d</a></p><nav style="display: flex"><a href="/blog">e</a></nav></body></html>');
        $operations = $view->getSession()->render()->getDisplayList()->getOperations();
        $links = array_values(array_unique(array_column($operations, 'href')));
        $this->assertSame(['https://symfony.com/doc/current/components/tui.html', 'https://symfony.com/doc/index.html', '#top', 'mailto:a@b.c', 'https://symfony.com/blog'], $links);
        $this->assertSame('/blog', $view->querySelector('nav a')->getAttribute('href'));
        $output = implode('', $view->getRoot()->render(new \Symfony\Component\Tui\Render\RenderContext(80, 8)));
        $this->assertStringContainsString(';https://symfony.com/doc/current/components/tui.html'."\x07", $output);
    }

    public function testUnsafeHyperlinkBytesCannotBecomeTerminalInstructions()
    {
        $view = (new HtmlBuilder())->build('<a href="https://example.test/&#27;]0;unsafe&#7;">Safe text</a>');
        $output = implode('', $view->getRoot()->render(new \Symfony\Component\Tui\Render\RenderContext(40, 4)));
        $this->assertStringNotContainsString("\x1b]0;unsafe", $output);
        $this->assertStringContainsString('Safe text', \Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes($output));
    }
}
