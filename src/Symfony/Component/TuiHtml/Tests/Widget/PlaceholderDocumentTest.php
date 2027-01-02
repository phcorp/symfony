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
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class PlaceholderDocumentTest extends TestCase
{
    public function testInputHintUsesNativeLineEndingsAndClipsToTheViewport()
    {
        $view = (new HtmlBuilder())->build('<style>html,body{margin:0;padding:0}input{width:100%;height:1lh;min-width:0;margin:0;padding:0;border:0}input:placeholder-shown{color:red}input:not(:placeholder-shown){color:blue}</style><input id="field" placeholder="Search'."\n".'files">');
        $input = $view->getById('field');
        $session = $view->getSession();
        $frame = static function (int $columns) use ($view): string {
            $view->getRoot()->setMediaContext(new MediaContext());

            return AnsiUtils::stripAnsiCodes($view->getRoot()->render(new RenderContext($columns, 24))[0] ?? '');
        };
        $line = $frame(40);
        $this->assertSame('red', $session->render()->getComputedStyle($input)['color']);
        $this->assertSame('> Searchfiles', rtrim($line));
        $this->assertSame(40, AnsiUtils::visibleWidth($line));
        $this->assertSame('> Sea', $frame(5));
        $session->focus($input);
        $session->handleTextInput('a');
        $this->assertSame('blue', $session->render()->getComputedStyle($input)['color']);
        $this->assertSame('> a', rtrim($frame(40)));
        $session->setValue($input, '');
        $this->assertSame('red', $session->render()->getComputedStyle($input)['color']);
        $input->removeAttribute('placeholder');
        $this->assertSame('blue', $session->render()->getComputedStyle($input)['color']);
    }
}
