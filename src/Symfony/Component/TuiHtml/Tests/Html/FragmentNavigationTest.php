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
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\RenderSession;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

final class FragmentNavigationTest extends TestCase
{
    private const HTML = <<<'HTML'
        <style>:target { font-weight: bold } h2:target::before { content: "→ " }</style>
        <p>Go to the <a href="#end">end</a> or <a href="#nowhere">nowhere</a></p>
        <div id="box" style="overflow: auto; max-height: 3">
          <p>line 1</p><p>line 2</p><p>line 3</p><p>line 4</p><p>line 5</p><p>line 6</p>
          <h2 id="end">The end</h2>
          <p>line 7</p><p>line 8</p><p>line 9</p>
        </div>
        <input id="field">
        HTML;

    public function testATextFragmentGoesToTheFirstMatchOfItsText()
    {
        [$tui, $view] = $this->mount();
        $session = $view->getSession();
        $box = $view->getById('box');
        $this->assertSame('auto', $session->render()->getComputedStyle($box)['overflow-y']);
        $this->assertTrue($session->navigate('#:~:text=line%208'));
        $tui->processRender();
        $this->assertSame([0.0, 7.0 * 16], $session->getScroll($box), 'Its line centered, on whole rows: Chrome scrolls 105px, which rounds to the seventh row.');
        $lines = $box->querySelectorAll('p, h2');
        $this->assertSame($lines[8], $session->getTarget(), 'The element of the text is the target, like :target in Chrome.');
        $this->assertSame('[line 8]', self::marked($session, $lines[8]), 'In the colors of a mark.');
        $this->assertSame('line 7', self::marked($session, $lines[7]));
        // A start and an end, across inline elements; the prefix and the suffix around it, not drawn
        $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<p id="a">one <em>two</em> three four</p><p id="b">x five y five z</p>');
        $session = $view->getSession();
        $text = static fn (string $id) => self::marked($session, $view->getById($id));
        $session->navigate('#:~:text=two,four');
        $this->assertSame('one [two][ three four]', $text('a'));
        $session->navigate('#:~:text=y-,five,-z');
        $this->assertSame('x five y [five] z', $text('b'), 'The five between y and z.');
        $this->assertSame('one two three four', $text('a'), 'The text of the fragment before is not drawn any more.');
        // Whole words only, and nothing when nothing matches
        $this->assertFalse($session->navigate('#:~:text=fiv'));
        $this->assertSame('x five y five z', $text('b'));
    }

    /**
     * Brackets the runs of the element's text drawn in the colors of a mark.
     */
    private static function marked(RenderSession $session, \Dom\Element $element): string
    {
        $runs = [];
        $walk = static function (Fragment $fragment, bool $marked = false) use (&$walk, &$runs, $element): void {
            $marked = '#ffff00' === ($fragment->style['background-color'] ?? null) || $marked;
            if (null !== $fragment->text && null !== $fragment->node && $element->contains($fragment->node)) {
                $last = array_key_last($runs);
                if (null !== $last && $runs[$last][0] === $fragment->node && $runs[$last][2] === $marked) {
                    $runs[$last][1] .= $fragment->text;
                } else {
                    $runs[] = [$fragment->node, $fragment->text, $marked];
                }
            }
            foreach ($fragment->children as $child) {
                $walk($child, $marked);
            }
        };
        $walk($session->render()->getLayout());

        return implode('', \array_map(static fn (array $run): string => $run[2] ? '['.$run[1].']' : $run[1], $runs));
    }

    private function mount(): array
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build(self::HTML)->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(40, 10);

        return [$tui, $view, static function () use ($terminal, $buffer): array {
            $buffer->write($terminal->consumeOutput());

            return explode("\n", $buffer->getScreen());
        }];
    }
}
