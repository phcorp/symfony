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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

final class ShadowRootTest extends TestCase
{
    public function testTheShadowTreeIsDrawnWithTheLightChildrenInItsSlots()
    {
        // Like Chrome, the inline host is sliced around the blocks of its shadow tree: its start edge before the title, its end edge before none
        $this->assertSame(['│Title', 'light', 'inner', '│none'], $this->render(<<<'HTML'
            <x-card>
              <template shadowrootmode="open">
                <style>:host { border: 1px solid; width: 12ch }</style>
                <slot name="title">No title</slot><div><slot>Fallback</slot></div><p>inner</p>
              </template>
              <b slot="title">Title</b><span>light</span><i slot="unknown">left out</i>
            </x-card>
            <x-empty><template shadowrootmode="closed"><slot>none</slot></template></x-empty>
            HTML));
    }

    public function testASlotIsInTheLineOfWhatItHolds()
    {
        $this->assertSame(['Name: Bob!'], $this->render('<div><template shadowrootmode="open">Name: <slot name="n">?</slot>!</template><b slot="n">Bob</b></div>'));
    }

    public function testOnlyTheFirstValidTemplateOfAHostIsItsShadowRoot()
    {
        $this->assertSame(['first L'], $this->render('<x-a><template shadowrootmode="open">first <slot></slot></template><template shadowrootmode="open">second</template><b>L</b></x-a>'), 'The second, not drawn, nor slotted.');
        $this->assertSame(['light'], $this->render('<div><template shadowrootmode="bogus">S</template><p>light</p></div>'), 'Not a mode.');
        $this->assertSame(['item'], $this->render('<ul><template shadowrootmode="open">S</template><li>item</li></ul>'), 'Not an element that can have one: its item drawn, its outside marker left of a list of no padding, like Chrome.');
    }

    public function testATreeInATree()
    {
        // Hosts of inline content, and slots of text: in the line, like in browsers
        $this->assertSame(['outer: inner: light'], $this->render(<<<'HTML'
            <x-outer>
              <template shadowrootmode="open">outer: <x-inner><template shadowrootmode="open">inner: <slot></slot></template><slot></slot></x-inner></template>
              light
            </x-outer>
            HTML));
    }

    private function render(string $html): array
    {
        $terminal = new VirtualTerminal(30, 8);
        $tui = new Tui(null, $terminal);
        \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>p, div { margin: 0 }</style>'.$html)->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(30, 8);
        $buffer->write($terminal->consumeOutput());

        return array_values(array_filter(\array_map('rtrim', explode("\n", $buffer->getScreen())), static fn (string $line) => '' !== $line));
    }
}
