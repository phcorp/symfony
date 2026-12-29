<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Compatibility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Terminal\ScreenBuffer;

final class CodeTypographyProfileTest extends TestCase
{
    #[DataProvider('densities')]
    public function testOriginalInlineTextKeepsItsTerminalEmphasis(string $density)
    {
        $html = '<p>a <strong>b</strong> <em>c</em> <code>d</code><br>e</p>';
        $document = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        [$session, $lines] = DocumentScenario::render($document, new ResourceLoader(), 20, 6, ['density' => $density], '#e5e5e5');
        $screen = new ScreenBuffer(20, 6);
        $screen->write(implode("\r\n", $lines));
        $this->assertSame(['a b c d', 'e'], array_values(array_filter(\array_map('rtrim', explode("\n", $screen->getScreen())))));
        $row = 'regular' === $density ? 1 : 0;
        $cells = $screen->getCells();
        $this->assertSame('b', $cells[$row][2]['char']);
        $this->assertStringStartsWith("\x1b[1;", $cells[$row][2]['style']);
        $this->assertSame('c', $cells[$row][4]['char']);
        $this->assertStringStartsWith("\x1b[3;", $cells[$row][4]['style']);
        $this->assertSame('d', $cells[$row][6]['char']);
        $this->assertTrue(TerminalCellSnapshot::sgrState($cells[$row][6]['style'])['inverse']);
        $this->assertSame('monospace', $session->render()->getComputedStyle($document->querySelector('code'))['font-family']);
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('densities')]
    public function testStandardAuthorFiltersAndPreformattedCodeControlTheCue(string $density)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><code id="default">a</code> <code id="colored" style="color:red">b</code> <code id="normal" style="filter:none;color:red">c</code><pre><code id="block">d</code></pre><kbd id="key">e</kbd><samp id="sample">f</samp>');
        $source = $document->saveHtml();
        [$session, $lines] = DocumentScenario::render($document, new ResourceLoader(), 20, 10, ['density' => $density], '#e5e5e5');
        $screen = new ScreenBuffer(20, 10);
        $screen->write(implode("\r\n", $lines));
        $cells = $screen->getCells();
        $result = $session->render();
        foreach (['default' => true, 'colored' => true, 'normal' => false, 'block' => false, 'key' => true, 'sample' => true] as $id => $inverse) {
            $element = $document->querySelector('#'.$id);
            $this->assertSame($inverse ? 'invert(1)' : 'none', $result->getComputedStyle($element)['filter']);
            $bounds = $result->getBounds($element)[0];
            $cell = $cells[(int) floor($bounds->y / 16)][(int) floor($bounds->x / 8)];
            $this->assertSame($element->textContent, $cell['char']);
            $this->assertSame($inverse, TerminalCellSnapshot::sgrState($cell['style'])['inverse']);
        }
        $this->assertSame('red', $result->getComputedStyle($document->querySelector('#normal'))['color']);
        $this->assertSame($source, $document->saveHtml());
    }

    public static function densities(): iterable
    {
        yield 'spacious' => ['regular'];
        yield 'condensed' => ['condensed'];
    }
}
