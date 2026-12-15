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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class PointerEventsInheritanceTest extends TestCase
{
    #[DataProvider('provideControls')]
    public function testGeneratedTextKeepsItsPointerEligibility(string $control, bool $inherited, bool $override)
    {
        $policy = $inherited ? '#wrapper{pointer-events:none}' : '#over{pointer-events:none}';
        $source =
            '<!doctype html><style>html,body{margin:0}'
            .'#under{position:absolute;left:0;top:0;width:200px;height:80px}'
            .'#wrapper{position:absolute;left:0;top:0}'
            .'#over{display:block;margin:0;width:120px;height:24px;border:0;padding:0;font:16px/20px monospace}'
            .$policy
            .($override ? '#over{pointer-events:auto}' : '')
            .'</style><div id="under" tabindex="0"></div><div id="wrapper" tabindex="0">'
            .$control
            .'</div>';
        $session = (new HtmlRenderer())->createSession($source, new RenderingContext(200, 80));
        $document = $session->getDocument();
        $original = $document->saveHtml();
        $over = $document->getElementById('over');
        $under = $document->getElementById('under');
        $target = $override ? $over : ($inherited ? $under : $document->getElementById('wrapper'));
        $result = $session->render();
        $this->assertSame($override ? 'auto' : 'none', $result->getComputedStyle($over)['pointer-events']);
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && str_contains($operation['text'], 'X')));
        $this->assertNotEmpty($text);
        $x = $text[0]['x'] + $text[0]['width'] / 2;
        $y = $text[0]['y'] + $text[0]['height'] / 2;
        $this->assertSame($target, $result->getElementAt($x, $y));
        $clicks = [];
        $session->on('click', static function ($event) use (&$clicks): void { $clicks[] = $event->target; });
        $session->handlePointer(new PointerEvent('down', $x, $y));
        $session->handlePointer(new PointerEvent('up', $x, $y));
        $this->assertSame([$target], $clicks);
        $this->assertSame($target, $session->getFocusedElement());
        $this->assertSame($original, $document->saveHtml());
    }

    public static function provideControls(): iterable
    {
        foreach ([
            'input' => '<input id="over" value="X">',
            'placeholder' => '<input id="over" placeholder="X">',
            'textarea' => '<textarea id="over">X</textarea>',
            'button' => '<button id="over" type="button">X</button>',
            'select' => '<select id="over"><option>X</option></select>',
            'paragraph' => '<p id="over" tabindex="0">X</p>',
            'span' => '<span id="over" tabindex="0">X</span>',
        ] as $name => $control) {
            yield $name.' direct' => [$control, false, false];
            yield $name.' inherited' => [$control, true, false];
            yield $name.' override' => [$control, true, true];
        }
    }
}
