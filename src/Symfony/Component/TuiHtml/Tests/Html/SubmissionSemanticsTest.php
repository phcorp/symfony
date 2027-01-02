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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\TuiHtml\Event\FormSubmitEvent;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class SubmissionSemanticsTest extends TestCase
{
    public function testSharedRulesPreserveNativePhpValuesAndBrowserMethodPolicy()
    {
        $session = (new HtmlRenderer())->createSession(
            '<form method=" POST "><textarea name="text" type="checkbox">hello</textarea>'
            .'<input name="repeat" value="one"><input name="repeat" value="two">'
            .'<input type="checkbox" name="tags[]" value="a" checked>'
            .'<input type="checkbox" name="tags[]" value="b" checked>'
            .'<button id="go" type="invalid" name="action" value="save">Go</button></form>',
            new RenderingContext(480, 480),
        );
        $events = [];
        $widget = new DocumentWidget($session);
        $widget->on(FormSubmitEvent::class, static function (FormSubmitEvent $event) use (&$events) { $events[] = $event; });
        $button = $session->getDocument()->getElementById('go');
        $session->focus($button);
        $widget->handleInput("\r");
        $this->assertCount(1, $events);
        $this->assertSame('get', $events[0]->getMethod(), 'Whitespace makes the method an invalid enumerated value.');
        $this->assertSame(['text' => 'hello', 'repeat' => 'two', 'tags' => ['a', 'b'], 'action' => 'save'], $events[0]->getValues());
        $this->assertSame($button, $events[0]->getSubmitter());
    }

    public function testUnnamedImageSubmitterUsesUnprefixedCoordinateFields()
    {
        $session = (new HtmlRenderer())->createSession('<form><input type="hidden" name="token" value="abc"><input id="go" type="image" alt="Go"></form>', new RenderingContext(480, 480));
        $events = [];
        $widget = new DocumentWidget($session);
        $widget->on(FormSubmitEvent::class, static function (FormSubmitEvent $event) use (&$events) { $events[] = $event; });
        $session->focus($session->getDocument()->getElementById('go'));
        $widget->handleInput("\r");
        $this->assertCount(1, $events);
        $this->assertSame(['token' => 'abc', 'x' => '0', 'y' => '0'], $events[0]->getValues());
    }
}
