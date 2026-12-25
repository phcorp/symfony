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
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\Css\ParsedStylesheet;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedSelectorNamespaceTest extends TestCase
{
    public function testTypesMatchHtmlElementsInAnyCaseAndSvgOnesInTheirs()
    {
        $session = new HtmlRenderer()->createSession('<style>DIV P { color: #ff0000 }</style><div><p id="p">p</p></div>', new RenderingContext(640, 480));
        $this->assertSame('#ff0000', $session->render()->getComputedStyle($session->getDocument()->getElementById('p'))['color']);
        $source = new HtmlRenderer()->createSession('<style>#f feFlood { flood-color: #00ff00 } #f feflood { flood-opacity: .5 }</style><svg><filter id="f"><feFlood/></filter></svg>', new RenderingContext(640, 480));
        $rules = new CssParser()->parse($source->getDocument()->querySelector('style')->textContent);
        $document = \Dom\XMLDocument::createFromString('<svg xmlns="http://www.w3.org/2000/svg"><filter id="f"><feFlood/></filter></svg>');
        $flood = $document->getElementsByTagName('feFlood')->item(0);
        $xml = $document->saveXml();
        $resolver = new StyleResolver();
        $resolver->resolve($document, 640, 480, [], null, 0, null, new ParsedStylesheet($rules));
        $record = $resolver->getCascadeRecord($flood);
        $this->assertSame(['flood-color' => '#00ff00'], array_intersect_key($record['cascaded'], array_flip(['flood-color', 'flood-opacity'])), 'An SVG element in its case only.');
        $this->assertArrayNotHasKey('flood-opacity', $record['declarations']);
        $this->assertSame($document, $flood->ownerDocument);
        $this->assertSame($flood, $document->getElementsByTagName('feFlood')->item(0));
        $this->assertSame($xml, $document->saveXml());
    }
}
