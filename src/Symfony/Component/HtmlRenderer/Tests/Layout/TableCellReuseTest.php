<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

class TableCellReuseTest extends TestCase
{
    /**
     * Cells kept from the previous frame are drawn as a table laid out from scratch would be.
     *
     * @param \Closure(\Dom\HTMLDocument): void $change
     */
    #[DataProvider('provideChanges')]
    public function testCellsKeptFromThePreviousFrameMatchAFreshLayout(string $collapse, \Closure $change)
    {
        $html = '<!doctype html><style>table { border-collapse: '.$collapse.' } td { border: 1px solid; padding: 2px }</style><table><tr><td id=a>aaa</td><td id=b>bbb</td></tr><tr><td id=c>ccc</td><td id=d>ddd</td></tr></table>';
        $session = $this->session($html);
        $session->render();
        $change($session->getDocument());

        $expected = $this->session($session->getDocument()->saveHtml())->render()->getDisplayList();

        $this->assertEquals($expected, $session->render()->getDisplayList());
    }

    public static function provideChanges(): iterable
    {
        foreach (['collapse', 'separate'] as $collapse) {
            yield $collapse.', the border above a cell grows' => [$collapse, static fn (\Dom\HTMLDocument $document) => $document->getElementById('a')->setAttribute('style', 'border-bottom: 9px solid')];
            yield $collapse.', the border beside a cell grows' => [$collapse, static fn (\Dom\HTMLDocument $document) => $document->getElementById('b')->setAttribute('style', 'border-left: 9px solid')];
            yield $collapse.', a column widens' => [$collapse, static fn (\Dom\HTMLDocument $document) => $document->getElementById('a')->textContent = 'aaaaaaaa'];
            yield $collapse.', a row grows' => [$collapse, static fn (\Dom\HTMLDocument $document) => $document->getElementById('b')->innerHTML = 'b<br>b'];
            yield $collapse.', the table narrows' => [$collapse, static fn (\Dom\HTMLDocument $document) => $document->querySelector('table')->setAttribute('style', 'width: 40px')];
        }
    }

    private function session(string $html): RenderSession
    {
        return (new HtmlRenderer())->createSession(\Dom\HTMLDocument::createFromString($html), new RenderingContext(800, 600, null, null, null, new FontStyle('serif', 16, 20), [], ''));
    }
}
