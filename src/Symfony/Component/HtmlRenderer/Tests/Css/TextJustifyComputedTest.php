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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class TextJustifyComputedTest extends TestCase
{
    public function testDistributeComputesToInterCharacterAndIsInherited()
    {
        // Chrome: getComputedStyle() gives inter-character, and the inheriting paragraph spreads "aa" to 2.57 characters of 8px
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div style="text-justify: distribute"><p id="p" style="text-align: justify; width: 80px; margin: 0"><span id="aa">aa</span> bb cc dd ee ff</p><p id="initial" style="text-justify: initial">x</p></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 100, null, null, null, null, [], ''));
        $this->assertSame('inter-character', $result->getComputedStyle($document->getElementById('p'))['text-justify']);
        $this->assertSame('auto', $result->getComputedStyle($document->getElementById('initial'))['text-justify']);
        $this->assertEqualsWithDelta(20.571428571428573, $result->getBounds($document->getElementById('aa'))[0]->width, 1e-9);
    }

    public function testALineLeftUnjustifiedIsAtTheStart()
    {
        // Chrome: with text-justify: none, the first line of a right-to-left paragraph is at the right, 2 characters in
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p dir="rtl" style="text-align: justify; text-justify: none; width: 80px; margin: 0"><span id="aa">aa</span> bb cc dd ee ff</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 100, null, null, null, null, [], ''));
        $this->assertSame(16.0, $result->getBounds($document->getElementById('aa'))[0]->x);
    }
}
