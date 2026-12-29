<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Html\TreeScope;

final class TreeScopeSourceNodesTest extends TestCase
{
    public function testSourceNodesAreThoseOfAnXPathQueryInTheSameOrder()
    {
        $document = \Dom\HTMLDocument::createFromString('<!--a--><!doctype html><html><head><title>t</title></head><body><template><p>in<!--c--></p></template><svg><a href="#">s</a><foreignObject><div>f<![CDATA[x]]></div></foreignObject></svg><?pi x?><p a="1" b="2">t<b>u</b>v</p><!--d--></body></html><!--z-->', \LIBXML_NOERROR);
        $document->body->append($document->createTextNode(''), $document->createComment('q'), $document->createTextNode('w'), $document->createProcessingInstruction('x', 'y'));
        $fragment = $document->createDocumentFragment();
        $fragment->append($document->createElement('i'), $document->createComment('r'), $document->createTextNode('s'));
        $fragment->firstChild->setAttribute('c', '3');
        $fragment->firstChild->append($document->createTextNode('j'));

        foreach ([$document, $document->body, $fragment] as $root) {
            foreach ([\Dom\CharacterData::class, \Dom\Text::class] as $data) {
                $this->assertSame(self::queried($document, $root, $data), TreeScope::sourceNodes($root, $data));
            }
        }
    }

    /**
     * @param class-string<\Dom\CharacterData> $data
     *
     * @return list<\Dom\Node>
     */
    private static function queried(\Dom\Document $document, \Dom\Node $root, string $data): array
    {
        $nodes = [];
        foreach ((new \Dom\XPath($document))->query('descendant::node()', $root) as $node) {
            if ($node instanceof \Dom\Element || $node instanceof $data) {
                $nodes[] = $node;
            }
            if ($node instanceof \Dom\Element) {
                foreach ($node->attributes as $attribute) {
                    $nodes[] = $attribute;
                }
            }
        }

        return $nodes;
    }
}
