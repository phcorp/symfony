<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Widget;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;

final class ComboboxWidgetTest extends TestCase
{
    public function testSuggestionsFollowTheValue()
    {
        [$tui, $view, $input] = $this->mount();
        $session = $view->getSession();
        $this->assertFalse(self::isOpen($view, $input), 'Nothing typed: closed.');
        $tui->handleInput('l');
        $this->assertTrue(self::isOpen($view, $input));
        $this->assertSame('yes', $session->render()->getComputedStyle($input)['--open'] ?? null, 'The input matches :open.');
        $this->assertSame(['Lyon', 'Lille', 'Marseille'], self::suggestions($view, $input), 'Those containing it, ignoring the case.');
        $this->assertSame($input, $session->getFocusedElement(), 'Typing goes on in the input.');
        $this->assertSame($view->getRoot(), $tui->getFocus());
        $tui->handleInput('y');
        $this->assertSame(['Lyon'], self::suggestions($view, $input));
        $tui->handleInput("\x1b");
        $this->assertFalse(self::isOpen($view, $input), 'Escape hides them.');
        $this->assertNull($session->render()->getComputedStyle($input)['--open'] ?? null);
        $this->assertSame('ly', $session->getValue($input));
        $tui->handleInput("\x1b[B");
        $this->assertTrue(self::isOpen($view, $input), 'Down shows them again.');
        $tui->handleInput("\r");
        $this->assertSame('Lyon', $session->getValue($input));
        $this->assertFalse(self::isOpen($view, $input));
        $this->assertSame('Lyon', $session->getValue($view->getById('city')));
    }

    public function testANumberFieldStepsAndAltDownOpensItsList()
    {
        [$tui, $view, $input] = $this->mount('<input id="size" type="number" aria-label="Size" list="sizes" step="2" value="10"><datalist id="sizes"><option>12</option><option>16</option><option>24</option></datalist><button id="after">After</button>');
        $session = $view->getSession();
        $tui->handleInput("\x1b[A");
        $this->assertSame('12', $session->getValue($input), 'Up steps.');
        $this->assertFalse(self::isOpen($view, $input), 'Stepping does not show the suggestions.');
        $tui->handleInput("\x1b[B");
        $this->assertSame('10', $session->getValue($input), 'Down steps too.');
        $this->assertFalse(self::isOpen($view, $input));
        $tui->handleInput("\x1b[1;3B");
        $this->assertTrue(self::isOpen($view, $input), 'Alt+Down shows them.');
        $tui->handleInput("\x1b[B");
        $this->assertSame('10', $session->getValue($input), 'Open, Down moves in the list.');
        $tui->handleInput("\r");
        $this->assertSame('16', $session->getValue($input));
        $tui->handleInput("\x7f");
        $tui->handleInput("\x7f");
        $tui->handleInput('1');
        $this->assertTrue(self::isOpen($view, $input), 'Typing shows those containing it.');
        $this->assertSame(['12', '16'], self::suggestions($view, $input));
    }

    public function testTheFocusLeavingHidesThem()
    {
        [$tui, $view, $input] = $this->mount();
        $tui->handleInput('l');
        $tui->processRender();
        $this->assertTrue(self::isOpen($view, $input));
        $view->getSession()->focus($view->getById('after'));
        $tui->processRender();
        $this->assertFalse(self::isOpen($view, $input));
    }

    private static function isOpen(HtmlView $view, \Dom\Element $input): bool
    {
        return [] !== $view->getSession()->render()->getBounds($input, 'picker');
    }

    /**
     * The suggestions drawn in the list of the input, top to bottom.
     */
    private static function suggestions(HtmlView $view, \Dom\Element $input): array
    {
        $result = $view->getSession()->render();
        $picker = $result->getBounds($input, 'picker')[0] ?? null;
        if (null === $picker) {
            return [];
        }
        // What is painted over the list, from its background on
        $texts = [];
        $painted = false;
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            $painted = $painted || 'rectangle' === $operation['type'] && [$picker->x, $picker->y, $picker->width, $picker->height] === [$operation['x'], $operation['y'], $operation['width'], $operation['height']];
            if ($painted && 'text' === $operation['type'] && '' !== trim($operation['text']) && $picker->contains($operation['x'], $operation['y'])) {
                $texts[] = trim($operation['text']);
            }
        }

        return $texts;
    }

    private function mount(string $html = '<input id="city" aria-label="City" list="cities"><datalist id="cities"><option>Paris</option><option>Lyon</option><option>Lille</option><option value="Marseille"></datalist><button id="after">After</button>'): array
    {
        $tui = new Tui(null, new VirtualTerminal(30, 12));
        $view = (new HtmlBuilder())->build('<style>input:open { --open: yes }</style>'.$html)->mount($tui);
        $tui->start();
        // The first Tab, like browsers: nothing has the focus before it
        $tui->handleInput("\x1b[17~");
        $tui->processRender();
        // In the line of the text, beside the button: the element is the input
        $input = $view->querySelector('input');
        $this->assertSame($input, $view->getSession()->getFocusedElement(), 'The element is the input.');

        return [$tui, $view, $input];
    }
}
