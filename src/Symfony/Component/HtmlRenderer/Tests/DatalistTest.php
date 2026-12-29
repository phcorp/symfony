<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class DatalistTest extends TestCase
{
    public function testCompletionPreservesTypedCaseAndIsAcceptedOnlyAtTheEnd()
    {
        $session = (new HtmlRenderer())->createSession('<input list="langs"><button>Next</button><datalist id="langs"><option value="PHP"><option>Python</option><option value="Perl" disabled></datalist>', new RenderingContext(300, 200));
        $input = $session->getDocument()->querySelector('input');
        $session->focus($input);
        $session->handleKey(new KeyboardEvent('p', 'p'));
        $this->assertSame('HP', $session->getCompletion($input));
        $session->handleKey(new KeyboardEvent('y', 'y'));
        $this->assertSame('thon', $session->getCompletion($input));
        $session->handleKey(new KeyboardEvent('Tab'));
        $this->assertSame('python', $session->getValue($input));
        $this->assertSame($input, $session->getFocusedElement());
        $this->assertNull($session->getCompletion($input));
        $session->handleKey(new KeyboardEvent('Tab'));
        $this->assertSame('button', $session->getFocusedElement()->localName);
    }

    public function testCompletionRespectsMaxlengthWithoutTrappingKeyboardFocus()
    {
        $session = (new HtmlRenderer())->createSession('<input list="words" maxlength="2" value="p"><button>Next</button><datalist id="words"><option>Python</option></datalist>', new RenderingContext(300, 200));
        $input = $session->getDocument()->querySelector('input');
        $session->focus($input);
        $session->handleKey(new KeyboardEvent('End'));
        $session->handleKey(new KeyboardEvent('Tab'));
        $this->assertSame('py', $session->getValue($input));
        $session->handleKey(new KeyboardEvent('Tab'));
        $this->assertSame('button', $session->getFocusedElement()->localName);
    }

    public function testNativeMutationAndReadonlyAndCaretDoNotAcceptStaleSuggestions()
    {
        $session = (new HtmlRenderer())->createSession('<input list="langs" value="p"><button>Next</button><datalist id="langs"><option>PHP</option></datalist>', new RenderingContext(300, 200));
        $input = $session->getDocument()->querySelector('input');
        $session->focus($input);
        $session->setTextSelection($input, 0, 0);
        $session->handleKey(new KeyboardEvent('ArrowRight'));
        $this->assertSame('p', $session->getValue($input));
        $session->getDocument()->querySelector('option')->setAttribute('disabled', '');
        $this->assertNull($session->getCompletion($input));
        $session->getDocument()->querySelector('option')->removeAttribute('disabled');
        $input->setAttribute('readonly', '');
        $session->handleKey(new KeyboardEvent('Tab'));
        $this->assertSame('button', $session->getFocusedElement()->localName);
        $this->assertSame('p', $session->getValue($input));
    }
}
