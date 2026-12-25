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

final class FormActivationTest extends TestCase
{
    public function testInvalidSubmissionFocusesTheFirstInvalidControl()
    {
        $session = (new HtmlRenderer())->createSession('<form><input id="first" required><input id="second" required><button id="go">Go</button></form>', new RenderingContext(320, 240));
        $document = $session->getDocument();
        $session->focus($document->getElementById('go'));
        $this->assertNull($session->handleKey(new KeyboardEvent('Enter')));
        $this->assertSame($document->getElementById('first'), $session->getFocusedElement());
        $session->setValue($document->getElementById('first'), 'filled');
        $session->focus($document->getElementById('go'));
        $this->assertNull($session->handleKey(new KeyboardEvent('Enter')));
        $this->assertSame($document->getElementById('second'), $session->getFocusedElement());
    }

    public function testAnInvalidUnslottedControlRejectsSubmissionWithoutTakingFocus()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><form><div><template shadowrootmode="open"><slot name="visible"></slot></template><input id="invalid" name="value" required></div><button id="go">Go</button></form>', new RenderingContext(320, 240));
        $session->render();
        $button = $session->getDocument()->getElementById('go');
        $session->focus($button);
        $this->assertNull($session->handleKey(new KeyboardEvent('Enter')));
        $this->assertSame($button, $session->getFocusedElement());
    }

    public function testEnterActivatesAnInputResetWithoutSubmitting()
    {
        $session = (new HtmlRenderer())->createSession('<form><input id="name" value="Ada"><input id="reset" type="reset"></form>', new RenderingContext(320, 240));
        $document = $session->getDocument();
        $session->setValue($document->getElementById('name'), 'Grace');
        $session->focus($document->getElementById('reset'));
        $this->assertNull($session->handleKey(new KeyboardEvent('Enter')));
        $this->assertSame('Ada', $session->getValue($document->getElementById('name')));
        $this->assertSame($document->getElementById('reset'), $session->getFocusedElement());
    }
}
