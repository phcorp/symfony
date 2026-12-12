<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Internal;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Render\RendererDecoratorInterface;
use Symfony\Component\Tui\Render\WidgetRendererInterface;
use Symfony\Component\TuiHtml\Internal\RendererChain;
use Symfony\Component\TuiHtml\Render\TerminalRenderer;

final class RendererChainTest extends TestCase
{
    public function testFindsARendererThroughItsDecorators()
    {
        $native = new Renderer();
        $terminal = new TerminalRenderer($native);
        $outer = new TerminalRenderer($terminal);

        $this->assertSame($native, RendererChain::find($outer, WidgetRendererInterface::class));
        $this->assertSame($outer, RendererChain::find($outer, TerminalRenderer::class), 'The given one first.');
        $this->assertSame($native, RendererChain::find($native, Renderer::class));
        $this->assertNull(RendererChain::find($native, TerminalRenderer::class));
        $this->assertNull(RendererChain::find(null, Renderer::class));
    }

    public function testDecoratorsInACycleFindNothing()
    {
        $first = $this->createStub(RendererDecoratorInterface::class);
        $second = $this->createStub(RendererDecoratorInterface::class);
        $first->method('getDecoratedRenderer')->willReturn($second);
        $second->method('getDecoratedRenderer')->willReturn($first);

        $this->assertNull(RendererChain::find($first, Renderer::class));
    }
}
