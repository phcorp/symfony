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

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Html\BoxBuilder;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class BoxDepthTest extends TestCase
{
    public function testDeepSourceTextSurvivesWithoutChangingTheNativeTree()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html>'.str_repeat('<div>', 3000).'deep'.str_repeat('</div>', 3000));
        $resolver = new StyleResolver(new ResourceLoader());
        $resolver->resolve($document, 100, 100);
        $styles = new \SplObjectStorage();
        foreach ($document->querySelectorAll('*') as $element) {
            $styles[$element] = ['display' => 'inline'];
        }
        $source = $document->saveHtml();
        $box = (new BoxBuilder($styles, $resolver, new ResourceCollection(new ResourceLoader()), new \SplObjectStorage()))->build($document->documentElement);
        [$text, $depth] = $this->contents($box);
        $this->assertSame('deep', $text);
        $this->assertLessThanOrEqual(512, $depth);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame(3000, $document->querySelectorAll('div')->length);
    }

    public function testOverflowDescendantsKeepTheirSourceOrder()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html>'.str_repeat('<i>', 510).'<a>1</a>2<b>3<s>4</s></b>5'.str_repeat('</i>', 510).'6');
        $resolver = new StyleResolver(new ResourceLoader());
        $resolver->resolve($document, 100, 100);
        $styles = new \SplObjectStorage();
        foreach ($document->querySelectorAll('*') as $element) {
            $styles[$element] = ['display' => 'inline'];
        }
        $box = (new BoxBuilder($styles, $resolver, new ResourceCollection(new ResourceLoader()), new \SplObjectStorage()))->build($document->documentElement);
        $this->assertSame('123456', $this->contents($box)[0]);
    }

    public function testDeepStyleVisibilityAndGeneratedCounterScopesKeepSourceSemantics()
    {
        $document = \Dom\HTMLDocument::createFromString(
            '<!doctype html><style>#scope{counter-reset:n;color:blue}#scope::before{content:"R"}'
            .'#scope::after{content:"Z"}.item{counter-increment:n}.item::before{content:counter(n)}'
            .'.hide{display:none}</style>'
            .str_repeat('<div>', 510)
            .'<section id="scope"><span class="item">A</span><span class="hide"><span class="item">leak</span></span><span class="item">B</span></section>',
        );
        $resolver = new StyleResolver(new ResourceLoader());
        $styles = $resolver->resolve($document, 100, 100);
        $source = $document->saveHtml();
        $box = (new BoxBuilder($styles, $resolver, new ResourceCollection(new ResourceLoader()), new \SplObjectStorage()))->build($document->documentElement);
        $this->assertSame('R1A2BZ', $this->contents($box)[0]);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame(3, $document->querySelectorAll('#scope .item')->length);
    }

    public function testDeepControlsAndOpaqueProvidersDoNotDuplicateChildren()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html>'.str_repeat('<div>', 510).'<button>Press</button><textarea>Note</textarea><select><option selected>Choice</option></select><details><summary>Summary</summary>closed</details><aside id="native">opaque child</aside>');
        $resolver = new StyleResolver(new ResourceLoader());
        $styles = $resolver->resolve($document, 100, 100);
        $native = $document->getElementById('native');
        $provider = new class implements \Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface {
            public function getIntrinsicSize(): \Symfony\Component\HtmlRenderer\Content\IntrinsicSize
            {
                return new \Symfony\Component\HtmlRenderer\Content\IntrinsicSize(0, 0, 0);
            }

            public function layout(float $width, float $availableHeight): \Symfony\Component\HtmlRenderer\Content\ContentLayout
            {
                return new \Symfony\Component\HtmlRenderer\Content\ContentLayout(0, new \Symfony\Component\HtmlRenderer\Paint\DisplayList());
            }
        };
        $calls = 0;
        $replacement = static function (\Dom\Element $node) use ($native, $provider, &$calls): ?\Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface {
            if ($node !== $native) {
                return null;
            }
            ++$calls;

            return $provider;
        };
        $box = (new BoxBuilder($styles, $resolver, new ResourceCollection(new ResourceLoader()), new \SplObjectStorage(), $replacement))->build($document->documentElement);
        $this->assertSame('PressNoteChoice▸ Summary', $this->contents($box)[0]);
        $this->assertSame(1, $calls);
        $this->assertSame('opaque child', $native->textContent);
    }

    public function testFixedGeneratedAndControlHelpersKeepTheirGeometryPastTheOwnerCap()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#part::before{content:"A" "B"}#part::after{content:"Z"}</style>'.str_repeat('<div>', 510).'<section id="part">C<input value="V"></section>');
        $resolver = new StyleResolver(new ResourceLoader());
        $styles = $resolver->resolve($document, 100, 100);
        $box = (new BoxBuilder($styles, $resolver, new ResourceCollection(new ResourceLoader()), new \SplObjectStorage()))->build($document->documentElement);
        [$text, $depth] = $this->contents($box);
        $this->assertSame('ABCVZ', $text);
        $this->assertLessThanOrEqual(515, $depth);
        $this->assertSame('V', $document->querySelector('input')->getAttribute('value'));
    }

    public function testNestedCounterResetsAndFollowingSiblingsMatchTheShallowSourceScopes()
    {
        $texts = [];
        foreach (['', str_repeat('<div>', 510)] as $prefix) {
            $document = \Dom\HTMLDocument::createFromString(
                '<!doctype html><style>html{counter-reset:n}#scope{counter-reset:n 10}.item{counter-increment:n}.item::before,#scope::after{content:counter(n)}</style>'
                .$prefix
                .'<section id="scope"><span class="item">A<span style="counter-reset:n 30"><span class="item">B</span>'
                .'</span></span><span class="item">C</span></section><span class="item">D</span>',
            );
            $resolver = new StyleResolver(new ResourceLoader());
            $styles = $resolver->resolve($document, 100, 100);
            $box = (new BoxBuilder($styles, $resolver, new ResourceCollection(new ResourceLoader()), new \SplObjectStorage()))->build($document->documentElement);
            $texts[] = $this->contents($box)[0];
        }
        $this->assertSame('11A31B12C1213D', $texts[0]);
        $this->assertSame($texts[0], $texts[1]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testProjectionBudgetIsReservedBeforeTheNextReplacementCallback()
    {
        ini_set('memory_limit', '512M');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><body></body>');
        $styles = new \SplObjectStorage();
        foreach ($document->querySelectorAll('*') as $element) {
            $styles[$element] = ['display' => 'inline'];
        }
        $boundary = $document->body;
        for ($i = 0; $i < 510; ++$i) {
            $child = $document->createElement('div');
            $boundary->appendChild($child);
            $styles[$child] = ['display' => 'inline'];
            $boundary = $child;
        }
        for ($i = 0; $i < 100001; ++$i) {
            $leaf = $document->createElement('i');
            $boundary->appendChild($leaf);
            $styles[$leaf] = ['display' => 'inline'];
        }
        $resolver = new StyleResolver(new ResourceLoader());
        $resolver->resolve(\Dom\HTMLDocument::createFromString('<!doctype html>'), 160, 160);
        $calls = 0;
        $replacement = static function (\Dom\Element $node) use (&$calls): ?\Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface {
            if ('i' === $node->localName) {
                ++$calls;
            }

            return null;
        };
        $builder = new BoxBuilder($styles, $resolver, new ResourceCollection(new ResourceLoader()), new \SplObjectStorage(), $replacement);
        try {
            $builder->build($document->documentElement);
            $this->fail('Expected the visual projection work budget to reject the frame.');
        } catch (\LengthException) {
            $this->assertSame(100000, $calls);
            $this->assertSame(100001, $boundary->childNodes->length);
        }
    }

    /**
     * Past the owner cap, with or without anonymous groups, the summary of an open flex <details> is built as one of its
     * items and the rest of its content as the content of a block, as below the cap.
     */
    public function testTheSummaryAndContentOfAFlexDetailsAreBuiltAsBelowTheOwnerCap()
    {
        $find = static function (\Symfony\Component\HtmlRenderer\Layout\Box $box, string $name) use (&$find): ?\Symfony\Component\HtmlRenderer\Layout\Box {
            if ($box->node instanceof \Dom\Element && $name === $box->node->localName && null === $box->pseudoElement) {
                return $box;
            }
            foreach ($box->children as $child) {
                if (null !== $found = $find($child, $name)) {
                    return $found;
                }
            }

            return null;
        };
        $expected = null;
        // Below the cap, with the <details> at the cap, so that its children are flattened, and past it, where no anonymous
        // group may be
        foreach ([[0, false], [0, true], [509, false], [509, true], [520, false]] as [$depth, $grouped]) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><body>'.str_repeat('<div>', $depth).'<details open style="display:flex"><summary style="display:inline;width:200px">S</summary><span style="width:50px">text</span></details>'.str_repeat('</div>', $depth));
            $resolver = new StyleResolver(new ResourceLoader());
            $styles = $resolver->resolve($document, 400, 200);
            $groups = null;
            if ($grouped) {
                $details = $document->querySelector('details');
                $groups = new \SplObjectStorage();
                $groups[$details] = iterator_to_array($details->childNodes, false);
            }
            $box = (new BoxBuilder($styles, $resolver, new ResourceCollection(new ResourceLoader()), new \SplObjectStorage(), null, $groups))->build($document->documentElement);
            $built = [$find($box, 'summary')->style['width'] ?? null, $find($box, 'span')->style['width'] ?? null];
            $this->assertSame($expected ??= ['200px', null], $built, \sprintf('depth %d%s', $depth, $grouped ? ', grouped' : ''));
        }
    }

    private function contents(\Symfony\Component\HtmlRenderer\Layout\Box $box): array
    {
        $stack = [[$box, 0]];
        $text = '';
        $depth = 0;
        while ($stack) {
            [$box, $current] = array_pop($stack);
            $depth = max($depth, $current);
            $text .= $box->text ?? '';
            foreach (array_reverse($box->children) as $child) {
                $stack[] = [$child, $current + 1];
            }
        }

        return [$text, $depth];
    }
}
