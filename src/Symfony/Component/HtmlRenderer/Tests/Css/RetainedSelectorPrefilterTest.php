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
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Css\SelectorRequirements;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;

final class RetainedSelectorPrefilterTest extends TestCase
{
    public function testRulesNamingElementsTheDocumentHasNoneOfAreNotQueried()
    {
        $html = '<style>mroot > :nth-child(2) { color: #ff0000 } :is(ol, menu) > li:nth-last-child(1) { color: #00ff00 } p > em:nth-child(2) { color: #0000ff }</style><div>'.str_repeat('x<br>', 10000).'</div><ul><li id="u">u</li></ul><ol><li id="o">o</li></ol><p id="p">a <em>b</em> <em>c</em></p>';
        $document = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 640, 480);
        $this->assertArrayNotHasKey('color', $resolver->getCascadeRecord($document->getElementById('u'))['declarations']);
        $this->assertSame('#00ff00', $styles[$document->getElementById('o')]['color'], 'One of the names of :is() is enough.');
        $emphasis = $document->getElementById('p')->getElementsByTagName('em');
        $this->assertSame('#0000ff', $styles[$emphasis->item(1)]['color'], 'An inline element, its name read too.');
        $this->assertSame('italic', $styles[$emphasis->item(1)]['font-style']);
        $this->assertNotSame('#0000ff', $styles[$emphasis->item(0)]['color']);
        $requirements = new SelectorRequirements();
        $names = SelectorRequirements::names($document);
        $this->assertFalse($requirements->mayMatch(Selector::parse('mroot > :nth-child(2)')->forHtml(), $names));
        $this->assertTrue($requirements->mayMatch(Selector::parse(':is(ol, menu) > li:nth-last-child(1)')->forHtml(), $names));
        $this->assertTrue($requirements->mayMatch(Selector::parse('p > em:nth-child(2)')->forHtml(), $names));
        $this->assertCount(10000, $document->getElementsByTagName('br'));
        $this->assertSame($source, $document->saveHtml());
    }
}
