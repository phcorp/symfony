<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Content;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class DatalistDocumentWidgetTest extends TestCase
{
    public function testNativeDocumentPopupPaintsAndAcceptsPointerChoice()
    {
        $view = new HtmlBuilder()->build('<!doctype html><style>html,body,p{margin:0}input{padding:0;border:0;width:12ch;line-height:16px}</style><input id="i" list="cities"><datalist id="cities"><option>Paris</option><option>Lyon</option><option>Lille</option></datalist><p>ABCDEFGHIJKLMNOPQRSTUVWXYZ</p>');
        $widget = $view->getRoot();
        $context = new RenderContext(40, 12);
        $widget->render($context);
        $session = $view->getSession();
        $input = $view->getById('i');
        $session->focus($input);
        $session->handleKey(new KeyboardEvent('l', 'l'));
        $text = implode("\n", \array_map(AnsiUtils::stripAnsiCodes(...), $widget->render($context)));
        $this->assertStringContainsString('Lyon', $text);
        $this->assertStringContainsString('Lille', $text);
        $target = null;
        for ($row = 0; $row < 12; ++$row) {
            for ($column = 0; $column < 40; ++$column) {
                if ('Lille' === ($session->render()->getHitWitness($column * 8 + 1, $row * 16 + 1)['suggestion'] ?? null)) {
                    $target = [$row, $column];
                    break 2;
                }
            }
        }
        $this->assertNotNull($target);
        $widget->handlePointerAt($target[0], $target[1], true);
        $this->assertSame('Lille', $session->getValue($input));
        $this->assertSame($input, $session->getFocusedElement());
        $this->assertSame([], $session->render()->getBounds($input, 'picker'));
    }
}
