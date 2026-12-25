<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class CycleCollectionTest extends TestCase
{
    public function testATypicalDocumentLeavesNoCyclesToCollect()
    {
        gc_disable();
        try {
            $this->render('<p>Warm-up</p>');
            gc_collect_cycles();
            $lines = $this->render('<style>p { text-indent: 2em } .j { text-align: justify; width: 20em } .c { columns: 2 }</style>'
                .'<h1>Title</h1><p>Some text with <b>bold</b> and <a href="#x">a link</a> that wraps across several lines of the page body.</p>'
                .'<p class="j">Justified text with enough words to fill more than one line so that the free space is shared out between the words.</p>'
                .'<div class="c"><p>First column text that goes on.</p><p>Second column text that goes on too.</p></div>'
                .'<ul><li>One</li><li>Two <i>items</i></li></ul><p style="unicode-bidi: plaintext">Plain text paragraph</p>'
                .'<table><tr><td>a</td><td>b</td></tr></table>');

            $this->assertNotEmpty($lines);
            $this->assertSame(0, gc_collect_cycles());
        } finally {
            gc_enable();
        }
    }

    private function render(string $html): array
    {
        $view = (new HtmlBuilder())->build($html);
        $view->getRoot()->setMediaContext(new MediaContext());

        return $view->getRoot()->render(new RenderContext(100, 40));
    }
}
