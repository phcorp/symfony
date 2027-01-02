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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ContextCaretVisibilityTest extends TestCase
{
    #[DataProvider('controls')]
    public function testViewportChangesPreserveScrollUntilCaretVisibilityIsRequested(string $html)
    {
        $context = new RenderingContext(320.5, 200, new MonospaceTextMeasurer(.5, 1), null, null, new FontStyle('monospace', 16, 16), [], '');
        $session = new HtmlRenderer()->createSession('<style>html,body{margin:0}input,textarea{box-sizing:content-box;width:calc(100vw - 20.25px);height:32px;font:16px/16px monospace;padding:0;border:0;margin:0;overflow:auto;scrollbar-width:none}</style>'.$html, $context);
        $control = $session->getDocument()->querySelector('input,textarea');
        $source = $session->getDocument()->saveHtml();
        $session->setValue($control, 'abcdefghijklmnopq');
        $session->focus($control);
        $this->assertSame([17, 17], $session->getTextSelection($control));
        $this->assertSame([0.0, 0.0], $session->getScroll($control));
        $session->setContext($context->withViewport(100.75, 200));
        $unrevealed = $session->render();
        $this->assertSame([0.0, 0.0], $session->getScroll($control));
        $session->scrollIntoView($control);
        $this->assertSame([0.0, 0.0], $session->getScroll($control));
        $this->assertSame($unrevealed, $session->render());
        $session->scrollIntoView($control, true);
        $result = $session->render();
        $port = $result->getScrollGeometry($control)->port;
        $this->assertSame(80.5, $port->width);
        $carets = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'caret' === $op['type']));
        $this->assertCount(1, $carets);
        $this->assertGreaterThanOrEqual($port->x, $carets[0]['x']);
        $this->assertLessThanOrEqual($port->x + $port->width, $carets[0]['x'] + $carets[0]['width']);
        $this->assertSame([56.5, 0.0], $session->getScroll($control));
        $this->assertSame([17, 17], $session->getTextSelection($control));
        $this->assertSame($control, $session->getFocusedElement());
        $this->assertSame('abcdefghijklmnopq', $session->getValue($control));
        $this->assertSame($source, $session->getDocument()->saveHtml());
        $session->setContext($context);
        $expanded = $session->render();
        $this->assertSame([0.0, 0.0], $session->getScroll($control));
        $this->assertSame([17, 17], $session->getTextSelection($control));
        $this->assertSame($expanded, $session->render());
    }

    #[DataProvider('nativeContexts')]
    public function testDefaultContextChangesKeepChromeScrollAndSelectionState(array $record)
    {
        [$width, $height, $dpr] = $record['viewport'];
        $context = new RenderingContext($width, $height, new MonospaceTextMeasurer(.5, 1), null, null, new FontStyle('monospace', 16, 16), ['resolution' => $dpr], '');
        $html = 'input' === $record['tag'] ? '<input>' : '<textarea wrap="off"></textarea>';
        $session = new HtmlRenderer()->createSession('<style>html,body{margin:0}input,textarea{box-sizing:content-box;width:calc(100vw - 20.25px);height:32px;font:16px/16px monospace;padding:0;border:0;margin:0;overflow:auto;scrollbar-width:none}</style>'.$html, $context);
        $control = $session->getDocument()->querySelector('input,textarea');
        $source = $session->getDocument()->saveHtml();
        $session->setValue($control, 'abcdefghijklmnopq');
        $session->focus($control);
        foreach ($record['states'] as $state) {
            $session->setContext($context->withViewport($state['viewport'][0], $state['viewport'][1]));
            $result = $session->render();
            $this->assertSame((float) $state['width'], $result->getScrollGeometry($control)->port->width);
            $this->assertSame([(float) $state['scroll'], 0.0], $session->getScroll($control));
            $this->assertSame($state['selection'], $session->getTextSelection($control));
            $this->assertSame($state['value'], $session->getValue($control));
            $this->assertSame($state['focused'], $session->getFocusedElement() === $control);
            $this->assertSame($source, $session->getDocument()->saveHtml());
        }
    }

    #[DataProvider('embeddedContexts')]
    public function testExplicitCaretRevealAlsoUpdatesAncestorDocumentPorts(int $depth, string $transform)
    {
        $html = '<style>html,body{margin:0}html{height:100vh;overflow:auto}textarea{display:block;width:120px;height:80px;font:16px/16px monospace;padding:0;border:0;overflow:auto;scrollbar-width:none}</style><textarea wrap="off"></textarea>';
        for ($index = 0; $index < $depth; ++$index) {
            $html = '<style>html,body{margin:0}html{height:100vh;overflow:auto}iframe{display:block;width:120px;height:80px;padding:0;border:0;'.$transform.'}</style><iframe srcdoc="'.htmlspecialchars($html).'"></iframe>';
        }
        $root = new HtmlRenderer()->createSession($html, new RenderingContext(80, 40, new MonospaceTextMeasurer(.5, 1), null, null, new FontStyle('monospace', 16, 16)));
        $leaf = $root;
        $owners = [];
        for ($index = 0; $index < $depth; ++$index) {
            $frame = $leaf->getDocument()->querySelector('iframe');
            $owners[] = [$leaf, $frame];
            $leaf = $leaf->getEmbeddedSession($frame);
        }
        $textarea = $leaf->getDocument()->querySelector('textarea');
        $leaf->setValue($textarea, "a\nb\nc\nd\ne");
        $leaf->focus($textarea);
        $root->scroll($root->getDocument()->documentElement, 0, 0);
        $leaf->scrollIntoView($textarea, true);
        $caret = array_values(array_filter($leaf->render()->getDisplayList()->getOperations(), static fn (array $op): bool => 'caret' === $op['type']));
        $this->assertCount(1, $caret);
        $bounds = new Rect($caret[0]['x'], $caret[0]['y'], $caret[0]['width'], $caret[0]['height']);
        foreach (array_reverse($owners) as [$owner, $frame]) {
            $bounds = $owner->render()->getViewportBounds($frame, $bounds);
            $this->assertNotNull($bounds);
        }
        $this->assertGreaterThanOrEqual(0.0, $bounds->y);
        $this->assertLessThanOrEqual(40.0, $bounds->y + $bounds->height);
        $this->assertGreaterThan(0.0, $root->getScroll($root->getDocument()->documentElement)[1]);
        $this->assertSame([9, 9], $leaf->getTextSelection($textarea));
        $this->assertSame($textarea, $leaf->getFocusedElement());
    }

    public static function embeddedContexts(): iterable
    {
        yield 'one frame' => [1, ''];
        yield 'three fractional transforms' => [3, 'transform:translate(.5px,2.25px) scale(.9);transform-origin:0 0'];
    }

    public static function nativeContexts(): iterable
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../Fixtures/ContextCaretNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($fixture['records'] as $record) {
            yield $record['tag'].' '.implode('x', $record['viewport']) => [$record];
        }
    }

    public static function controls(): iterable
    {
        yield 'input' => ['<input>'];
        yield 'textarea' => ['<textarea wrap="off"></textarea>'];
    }
}
