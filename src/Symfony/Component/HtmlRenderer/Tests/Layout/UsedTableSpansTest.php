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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Html\BoxBuilder;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingFrame;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

class UsedTableSpansTest extends TestCase
{
    #[DataProvider('provideSpans')]
    public function testHostSpanUsesHtmlPlacementWithoutChangingSourceOrCascade(string $html, string $attribute, int $span)
    {
        $source = \Dom\HTMLDocument::createFromString($html);
        $node = $source->getElementById('target');
        $original = $node->getAttribute($attribute);
        $expected = \Dom\HTMLDocument::createFromString($html);
        $expectedNode = $expected->getElementById('target');
        $expectedNode->setAttribute($attribute, (string) $span);
        $context = new RenderingContext(120, 120);
        $renderer = new HtmlRenderer();
        $reference = $renderer->render($expected, $context);
        $plain = $renderer->render($source, $context);
        $result = (new RenderingFrame())->compute($source, $context, [[$node, ['table-spans' => [$attribute => $span]]]]);
        $bounds = static fn ($rect): array => [$rect->x, $rect->y, $rect->width, $rect->height];
        $this->assertSame(\array_map($bounds, $reference->getBounds($expectedNode)), \array_map($bounds, $result->getBounds($node)));
        $cells = static function ($document, $frame) use ($bounds): array {
            $result = [];
            foreach ($document->getElementsByTagName('td') as $cell) {
                $result[] = \array_map($bounds, $frame->getBounds($cell));
            }

            return $result;
        };
        $this->assertSame($cells($expected, $reference), $cells($source, $result));
        $this->assertSame($original, $node->getAttribute($attribute));
        $this->assertSame($plain->getComputedStyle($node), $result->getComputedStyle($node));
        $this->assertSame($node, $source->getElementById('target'));
    }

    public static function provideSpans(): iterable
    {
        yield 'cell columns' => ['<!doctype html><style>table{width:90px;table-layout:fixed;border-spacing:0}td[colspan="1"]{color:red}td[colspan="2"]{color:blue}</style><table><tr><td id="target" colspan="1">A</td><td>B</td></tr><tr><td>C</td><td>D</td><td>E</td></tr></table>', 'colspan', 2];
        yield 'cell rows' => ['<!doctype html><style>table{width:90px;border-spacing:0}</style><table><tbody><tr><td id="target" rowspan="1">A</td><td>B</td></tr><tr><td>C</td><td>D</td></tr><tr><td>E</td><td>F</td></tr></tbody></table>', 'rowspan', 2];
        yield 'zero rows ends at rowgroup' => ['<!doctype html><style>table{width:90px;border-spacing:0}</style><table><tbody><tr><td id="target" rowspan="1">A</td><td>B</td></tr><tr><td>C</td></tr></tbody><tbody><tr><td>D</td><td>E</td></tr></tbody></table>', 'rowspan', 0];
        yield 'column span' => ['<!doctype html><style>table{width:90px;table-layout:fixed;border-spacing:0}col{width:20px}</style><table><col id="target" span="1"><tr><td>A</td><td>B</td><td>C</td></tr></table>', 'span', 2];
        yield 'column group span' => ['<!doctype html><style>table{width:90px;table-layout:fixed;border-spacing:0}colgroup{width:20px}</style><table><colgroup id="target" span="1"></colgroup><tr><td>A</td><td>B</td><td>C</td></tr></table>', 'span', 2];
    }

    public function testHighlightReconstructionKeepsTheUsedCellSpan()
    {
        $html = '<!doctype html><style>table{width:90px;table-layout:fixed;border-spacing:0}::highlight(found){color:green}</style><table><tr><td id="target" colspan="1">A</td><td>B</td></tr><tr><td>C</td><td>D</td><td>E</td></tr></table>';
        $document = \Dom\HTMLDocument::createFromString($html);
        $node = $document->getElementById('target');
        $expected = \Dom\HTMLDocument::createFromString($html);
        $expectedNode = $expected->getElementById('target');
        $expectedNode->setAttribute('colspan', '2');
        $highlight = ['highlights' => ['found' => [['A'], false]]];
        $context = new RenderingContext(120, 120);
        $reference = (new RenderingFrame())->compute($expected, $context, [[$expected->documentElement, $highlight]]);
        $result = (new RenderingFrame())->compute($document, $context, [[$document->documentElement, $highlight], [$node, ['table-spans' => ['colspan' => 2]]]]);
        $this->assertSame($reference->getBounds($expectedNode)[0]->width, $result->getBounds($node)[0]->width);
        $this->assertSame('1', $node->getAttribute('colspan'));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && 'A' === $op['text']));
        $this->assertNotEmpty($text);
        $this->assertSame('#008000', $text[0]['color']);
    }

    public function testGeneratedAndAnonymousBoxesDoNotAcquirePrincipalSpans()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#target::before{content:"before"}</style><table><tr><td id="target">text</td></tr></table>');
        $node = $document->getElementById('target');
        $resources = new ResourceCollection(new ResourceLoader());
        $resolver = new StyleResolver($resources);
        $styles = $resolver->resolve($document, 120, 120);
        $states = new \SplObjectStorage();
        $states[$node] = ['table-spans' => ['colspan' => 2]];
        $groups = new \SplObjectStorage();
        $groups[$node] = [['style' => ['display' => 'block'], 'children' => [$node->firstChild]]];
        $box = new BoxBuilder($styles, $resolver, $resources, $states, null, $groups)->build($node);
        $this->assertSame(['colspan' => 2], $box->tableSpans);
        $this->assertCount(2, $box->children);
        $this->assertSame('before', $box->children[0]->pseudoElement);
        $this->assertSame([], $box->children[0]->tableSpans);
        $this->assertNull($box->children[1]->node);
        $this->assertSame([], $box->children[1]->tableSpans);
    }

    public function testOwnedSpansDoNotRetainCallerReferences()
    {
        $span = 2;
        $box = new Box(null, 'table-cell', [], [], 'A', null, null, null, null, null, null, null, [], [], ['colspan' => &$span]);
        $span = 999999;
        $this->assertSame(['colspan' => 2], $box->tableSpans);
    }

    public function testUnknownStructuralStateCannotRetainObjects()
    {
        $this->expectException(\InvalidArgumentException::class);
        new Box(null, 'table-cell', [], [], null, null, null, null, null, null, null, null, [], [], ['owner' => new \stdClass()]);
    }
}
