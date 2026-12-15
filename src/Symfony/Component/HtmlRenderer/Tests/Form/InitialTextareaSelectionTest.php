<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Form;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class InitialTextareaSelectionTest extends TestCase
{
    public function testInitialSelectionAndProgrammaticValueReplacement()
    {
        $session = new HtmlRenderer()->createSession('<textarea maxlength="3">ab</textarea>', new RenderingContext(300, 200));
        $textarea = $session->getDocument()->querySelector('textarea');
        self::assertSame([0, 0], $session->getTextSelection($textarea));
        $session->focus($textarea);
        self::assertSame([0, 0], $session->getTextSelection($textarea));
        $session->key(new KeyboardEvent('Unidentified', 'c'));
        self::assertSame('cab', $session->getValue($textarea));
        self::assertSame([1, 1], $session->getTextSelection($textarea));
        $session->key(new KeyboardEvent('Unidentified', 'd'));
        self::assertSame('cab', $session->getValue($textarea));
        $session->key(new KeyboardEvent('Backspace'));
        self::assertSame('ab', $session->getValue($textarea));
        $session->setValue($textarea, 'replacement');
        self::assertSame('replacement', $session->getValue($textarea));
        self::assertSame([11, 11], $session->getTextSelection($textarea));
    }

    public function testFocusRevealsTheExistingCaretWithoutChangingItsSelection()
    {
        $session = new HtmlRenderer()->createSession('<style>textarea{box-sizing:content-box;width:80px;height:32px;font:16px/16px monospace;padding:0;border:0;scrollbar-width:none}</style><textarea wrap="off"></textarea><button>Next</button>', new RenderingContext(300, 200));
        $textarea = $session->getDocument()->querySelector('textarea');
        $source = $session->getDocument()->saveHtml();
        $session->setValue($textarea, 'abcdefghijklmnopq');
        self::assertSame([17, 17], $session->getTextSelection($textarea));
        self::assertSame([0.0, 0.0], $session->getScroll($textarea));
        $session->focus($textarea);
        self::assertGreaterThan(0, $session->getScroll($textarea)[0]);
        $result = $session->render();
        $port = $result->getScrollGeometry($textarea)->port;
        $caret = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'caret' === $operation['type']));
        self::assertCount(1, $caret);
        self::assertGreaterThanOrEqual($port->x, $caret[0]['x']);
        self::assertLessThanOrEqual($port->x + $port->width, $caret[0]['x'] + $caret[0]['width']);
        self::assertSame([17, 17], $session->getTextSelection($textarea));
        self::assertSame('abcdefghijklmnopq', $session->getValue($textarea));
        self::assertSame($source, $session->getDocument()->saveHtml());
        $session->key(new KeyboardEvent('Home'));
        self::assertSame([0.0, 0.0], $session->getScroll($textarea));
        $session->focus($session->getDocument()->querySelector('button'));
        $session->focus($textarea);
        self::assertSame([0, 0], $session->getTextSelection($textarea));
        self::assertSame([0.0, 0.0], $session->getScroll($textarea));
    }

    public function testPointerPlacementUsesTheClickedPositionBeforeRevealingAPreviousCaret()
    {
        foreach (['<input>', '<textarea wrap="off"></textarea>'] as $html) {
            $session = new HtmlRenderer()->createSession('<style>input,textarea{width:24px;height:16px;border:0;padding:0;margin:0;font:16px/16px monospace;scrollbar-width:none}</style>'.$html, new RenderingContext(300, 200));
            $control = $session->getDocument()->querySelector('input,textarea');
            $source = $session->getDocument()->saveHtml();
            $session->setValue($control, 'abcdef');
            self::assertSame([6, 6], $session->getTextSelection($control));
            $bounds = $session->render()->getBounds($control)[0];
            $session->handlePointer(new PointerEvent('down', $bounds->x + 1, $bounds->y + 1));
            self::assertSame([0, 0], $session->getTextSelection($control));
            $session->handlePointer(new PointerEvent('move', $bounds->x + 100, $bounds->y + 1));
            $session->handlePointer(new PointerEvent('up', $bounds->x + 100, $bounds->y + 1));
            self::assertSame([0, 6], $session->getTextSelection($control));
            self::assertSame($source, $session->getDocument()->saveHtml());
        }
    }

    public function testInitialSelectionUsesTheStartOfUnicodeTextAndSurvivesFocusChanges()
    {
        $session = new HtmlRenderer()->createSession('<textarea>é👩‍👩‍👧‍👦Z</textarea><button>Next</button>', new RenderingContext(300, 200));
        $textarea = $session->getDocument()->querySelector('textarea');
        $session->focus($textarea);
        self::assertSame([0, 0], $session->getTextSelection($textarea));
        $session->key(new KeyboardEvent('ArrowRight'));
        self::assertSame([1, 1], $session->getTextSelection($textarea));
        $session->focus($session->getDocument()->querySelector('button'));
        $session->focus($textarea);
        self::assertSame([1, 1], $session->getTextSelection($textarea));
        self::assertSame('é👩‍👩‍👧‍👦Z', $session->getValue($textarea));
    }
}
