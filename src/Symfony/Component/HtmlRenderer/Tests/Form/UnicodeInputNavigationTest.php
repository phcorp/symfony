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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class UnicodeInputNavigationTest extends TestCase
{
    public function testUnicodeNavigationUsesGraphemeSelectionInsteadOfTheRetiredByteGetter()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><input value="héllo">', new RenderingContext(400, 200));
        $input = $session->getDocument()->querySelector('input');
        $session->focus($input);
        $this->assertSame([0, 0], $session->getTextSelection($input));
        $session->handleKey(new KeyboardEvent('End'));
        $this->assertSame([5, 5], $session->getTextSelection($input));
        $session->handleKey(new KeyboardEvent('ArrowLeft'));
        $session->handleKey(new KeyboardEvent('ArrowLeft'));
        $this->assertSame([3, 3], $session->getTextSelection($input));
        $session->handleKey(new KeyboardEvent('Home'));
        $this->assertSame([0, 0], $session->getTextSelection($input));
        $this->assertSame('héllo', $session->getValue($input));
    }
}
