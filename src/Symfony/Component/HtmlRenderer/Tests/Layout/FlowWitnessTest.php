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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\FlowWitness;

final class FlowWitnessTest extends TestCase
{
    public function testKeptBlocksAreHashedOnceAndGiveTheKeyOfTheirContent()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>first</p><p>second</p>');
        // Boxes hold their nodes, whose objects the scroll offsets of the witness tell apart
        $nodes = [$document->documentElement, $document->body];
        $flowWitness = new FlowWitness();
        [$first, $second] = $this->paragraphs($document);
        $key = $this->witness($flowWitness, $this->root($document, [$first, $second]))['key'];

        // Boxes built again give the same key as kept ones
        $this->assertSame($key, $this->witness($flowWitness, $this->root($document, $this->paragraphs($document)))['key']);
        // A kept block is not hashed again: what the engine kept for it stands for its subtree
        (new \ReflectionProperty(FlowWitness::class, 'subtreeWitnesses'))->getValue($flowWitness)[$first] = false;
        $this->assertNull($this->witness($flowWitness, $this->root($document, [$first, $second])));
        $this->assertNotNull($this->witness($flowWitness, $this->root($document, $this->paragraphs($document))));
    }

    public function testAnotherDocumentUrlChangesTheKeyOfKeptBlocks()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>first</p><p>second</p>');
        $document->documentURI = 'https://example.com/a/';
        $flowWitness = new FlowWitness();
        $root = $this->root($document, $this->paragraphs($document));
        $key = $this->witness($flowWitness, $root)['key'];
        $document->documentURI = 'https://example.com/b/';

        $this->assertNotSame($key, $this->witness($flowWitness, $root)['key']);
    }

    public function testKeptBlocksCountTowardsTheLimitOnBoxes()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>text</p>');
        $paragraph = $document->querySelector('p');
        // 101 boxes, which the root holds many times over
        $block = new Box($paragraph, 'block', [], array_map(static fn (int $i): Box => new Box($paragraph->firstChild, 'inline', [], [], 'text'), range(1, 100)));
        $flowWitness = new FlowWitness();

        $this->assertNotNull($this->witness($flowWitness, $this->root($document, array_fill(0, 190, $block))));
        $this->assertNull($this->witness($flowWitness, $this->root($document, array_fill(0, 200, $block))));
    }

    public function testABlockInsideABlockOfTheSameElementCountsItsNodesOnce()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div>'.str_repeat('<!---->', 15000).'</div>');
        $element = $document->querySelector('div');
        $flowWitness = new FlowWitness();

        $this->assertNotNull($this->witness($flowWitness, $this->root($document, [new Box($element, 'block', [], [new Box($element, 'block')])])));
    }

    /**
     * @return list<Box>
     */
    private function paragraphs(\Dom\HTMLDocument $document): array
    {
        return array_map(static fn (\Dom\Element $paragraph): Box => new Box($paragraph, 'block', ['display' => 'block'], [new Box($paragraph->firstChild, 'inline', [], [], $paragraph->textContent)]), iterator_to_array($document->querySelectorAll('p')));
    }

    /**
     * @param list<Box> $children
     */
    private function root(\Dom\HTMLDocument $document, array $children): Box
    {
        return new Box($document->documentElement, 'block', [], [new Box($document->body, 'block', [], $children)]);
    }

    private function witness(FlowWitness $flowWitness, Box $root): ?array
    {
        return $flowWitness->witness($root, 100.0, 100.0);
    }
}
