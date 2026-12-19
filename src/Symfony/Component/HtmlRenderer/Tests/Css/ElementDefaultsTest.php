<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\ElementDefaults;

final class ElementDefaultsTest extends TestCase
{
    public function testElementsGetTheirDefaultDisplay()
    {
        $document = \Dom\HTMLDocument::createFromString('<table><tr id="row"><td id="cell">A</td></tr></table><p id="p" hidden>B</p><span id="span">C</span><dialog id="dialog"></dialog>', \LIBXML_NOERROR);

        $this->assertSame('table-row', $this->defaults($document->getElementById('row'))['display']);
        $this->assertSame('table-cell', $this->defaults($document->getElementById('cell'))['display']);
        $this->assertSame('none', $this->defaults($document->getElementById('p'))['display']);
        $this->assertSame('inline', $this->defaults($document->getElementById('span'))['display']);
        $this->assertSame('none', $this->defaults($document->getElementById('dialog'))['display']);

        // Elements the HTML rendering section hides
        $document = \Dom\HTMLDocument::createFromString('<map name="m"><area id="area" href="#a"></map><object><param id="param"></object><noembed id="noembed">E</noembed><noframes id="noframes">F</noframes>', \LIBXML_NOERROR);
        foreach (['area', 'param', 'noembed', 'noframes'] as $id) {
            $this->assertSame('none', $this->defaults($document->getElementById($id))['display'], $id);
        }
    }

    public function testListMarkersDependOnTheNesting()
    {
        $document = \Dom\HTMLDocument::createFromString('<ul id="outer"><li><ul id="inner"><li><menu id="deep"></menu></li></ul></li></ul><ol id="ol"></ol><details open><summary id="summary">S</summary></details>', \LIBXML_NOERROR);

        $this->assertSame('disc', $this->defaults($document->getElementById('outer'))['list-style-type']);
        $this->assertSame('circle', $this->defaults($document->getElementById('inner'))['list-style-type']);
        $this->assertSame('square', $this->defaults($document->getElementById('deep'))['list-style-type']);
        $this->assertSame('decimal', $this->defaults($document->getElementById('ol'))['list-style-type']);
        $summary = $this->defaults($document->getElementById('summary'));
        $this->assertSame('disclosure-open', $summary['list-style-type']);
        $this->assertSame('list-item', $summary['display']);
    }

    public function testInheritedValuesAreKept()
    {
        $document = \Dom\HTMLDocument::createFromString('<p id="p">A</p><p id="rtl" dir="rtl">B</p>', \LIBXML_NOERROR);

        $values = $this->defaults($document->getElementById('p'), ['color' => 'red', 'direction' => 'rtl', 'list-style-type' => 'square']);
        $this->assertSame(['color' => 'red', 'direction' => 'rtl', 'list-style-type' => 'square', 'list-style-position' => 'outside', 'display' => 'block'], $values);
        $this->assertSame(['color' => 'CanvasText', 'direction' => 'rtl', 'list-style-type' => 'disc', 'list-style-position' => 'outside', 'display' => 'block'], $this->defaults($document->getElementById('rtl')));
    }

    public function testSelectOptionsAreBlocksInListBoxes()
    {
        $document = \Dom\HTMLDocument::createFromString('<select id="list" size="3"><option id="listed">A</option></select><select id="drop"><option id="dropped">B</option></select>', \LIBXML_NOERROR);
        $states = new \WeakMap();

        $this->assertSame('block', $this->defaults($document->getElementById('listed'), [], $states)['display']);
        $this->assertSame('none', $this->defaults($document->getElementById('dropped'), [], $states)['display']);
        $drop = $document->getElementById('drop');
        $states[$drop] = ['picker-open' => true];
        $this->assertSame('block', $this->defaults($document->getElementById('dropped'), [], $states)['display']);
    }

    private function defaults(\Dom\Element $element, array $values = [], ?\WeakMap $states = null): array
    {
        ElementDefaults::apply($values, $element, $states ?? new \WeakMap(), 'ltr');

        return $values;
    }
}
