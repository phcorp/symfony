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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class TerminalDocumentFontProfileTest extends TestCase
{
    public function testTheTerminalDefaultRemainsExplicitlyMonospace()
    {
        $view = (new HtmlBuilder())->build('<p>Terminal</p>');
        $this->assertSame('monospace', $view->getSession()->getContext()->defaultFont->family);
        $view->getRoot()->render(new RenderContext(20, 4));
        $this->assertSame('monospace', $view->getSession()->getContext()->defaultFont->family);
        $this->assertSame('monospace', $view->getSession()->render()->getComputedStyle($view->querySelector('p'))['font-family']);
    }

    public function testAnExplicitCallerFontIsNotReplacedByEitherProfile()
    {
        $font = new FontStyle('Example Sans', 18, 24);
        $view = (new HtmlBuilder(new RenderingContext(160, 64, null, null, null, $font)))->build('<p>Caller</p>');
        $view->getRoot()->render(new RenderContext(20, 4));
        $this->assertSame($font, $view->getSession()->getContext()->defaultFont);
        $this->assertSame('Example Sans', $view->getSession()->render()->getComputedStyle($view->querySelector('p'))['font-family']);
    }
}
