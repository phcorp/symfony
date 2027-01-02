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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\ContainerMap;
use Symfony\Component\HtmlRenderer\Layout\ContainerMetrics;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LazyTranslation;
use Symfony\Component\HtmlRenderer\Layout\ScrollGeometry;

class ContainerMetricsTest extends TestCase
{
    public function testFingerprintRetainsFractionalChangesRegardlessOfSerializePrecision()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div></div>');
        $node = $document->querySelector('div');
        $metrics = new ContainerMap();
        $previous = ini_set('serialize_precision', '3');
        try {
            $metrics[$node] = ['width' => 100.01];
            $first = ContainerMetrics::fingerprint($metrics);
            $metrics[$node] = ['width' => 100.02];
            $this->assertNotSame($first, ContainerMetrics::fingerprint($metrics));
            $metrics[$node] = ['width' => 100.01];
            $this->assertSame($first, ContainerMetrics::fingerprint($metrics));
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    public function testCopiesGiveTheMetricsOfTheFragmentsTheyMoveWithoutBeingBuilt()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><main><section><p></p><b></b></section><aside></aside></main>');
        [$main, $section, $p, $b, $aside] = \array_map($document->querySelector(...), ['main', 'section', 'p', 'b', 'aside']);
        $styles = new \SplObjectStorage();
        $styles[$main] = ['border-left-width' => '1.3', 'padding-top' => '0.7'];
        $styles[$section] = ['transition' => 'height 1s', 'padding-top' => '0.3'];
        $styles[$p] = [];
        $styles[$b] = ['position' => 'absolute'];
        $styles[$aside] = ['position' => 'fixed'];
        $source = new Fragment($main, new Rect(0.1, 0.2, 300, 200), $styles[$main], null, [
            new Fragment($section, new Rect(1.1, 1.3, 200, 50.7), $styles[$section], null, [
                new Fragment($p, new Rect(1.1, 1.6, 200, 20.3), $styles[$p]),
                new Fragment($b, new Rect(1.1, 90, 20, 20), $styles[$b]),
            ]),
            new Fragment($aside, new Rect(5, 5, 10, 10), $styles[$aside]),
        ]);
        // Offsets whose sum rounds otherwise than adding them one after the other, as copies do
        $copy = LazyTranslation::translate(LazyTranslation::translate($source, 0.7, 20), 0.1, 200.7);

        $walked = ContainerMetrics::collect($styles, $copy, new \SplObjectStorage());

        $this->assertTrue((new \ReflectionClass(Fragment::class))->isUninitializedLazyObject($copy));
        $build = static function (Fragment $fragment) use (&$build): void {
            \array_map($build, $fragment->children);
        };
        $build($copy);
        $read = ContainerMetrics::collect($styles, $copy, new \SplObjectStorage());
        $this->assertSame(ContainerMetrics::fingerprint($read), ContainerMetrics::fingerprint($walked));
        $this->assertSame([(1.1 + 0.7) + 0.1, (1.3 + 20.0) + 200.7, 200.0, 50.7], $walked[$section]['bounds']);
        $this->assertSame([5.0, 5.0, 10.0, 10.0], $walked[$aside]['bounds']);
        // The child placed absolutely does not count, and an element without transitions has no use for it
        $this->assertSame(((1.6 + 20.0) + 200.7 + 20.3) - ((1.3 + 20.0) + 200.7 + 0.3), $walked[$section]['intrinsic-height']);
        $this->assertArrayNotHasKey('intrinsic-height', $walked[$main]);
    }

    public function testAnElementIsMeasuredFromTheFragmentsOfItsAncestorsAlone()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><main><section><p></p></section><aside><b></b></aside></main>');
        [$main, $section, $p, $aside, $b] = \array_map($document->querySelector(...), ['main', 'section', 'p', 'aside', 'b']);
        $styles = new \SplObjectStorage();
        foreach ([$main, $section, $p, $aside, $b] as $element) {
            $styles[$element] = ['padding-top' => '1'];
        }
        $unread = (new \ReflectionClass(Fragment::class))->newLazyGhost(static function (): void {
            throw new \LogicException('A fragment that holds none of the element or its ancestors was read.');
        });
        $root = new Fragment($main, new Rect(0, 0, 300, 200), $styles[$main], null, [
            new Fragment($section, new Rect(0, 1, 300, 50), $styles[$section], null, [new Fragment($p, new Rect(0, 2, 300, 20), $styles[$p])]),
            new Fragment($aside, new Rect(0, 51, 300, 50), $styles[$aside], null, [$unread]),
        ]);

        $metrics = ContainerMetrics::collect($styles, $root, new \SplObjectStorage());

        $this->assertSame([0.0, 2.0, 300.0, 20.0], $metrics[$p]['bounds']);
        $this->assertSame(49.0, $metrics[$section]['height']);
        $this->assertSame(199.0, $metrics[$main]['height']);
        $this->assertSame(['padding-top' => '1'], $metrics->value($b, 'style'));
        $this->assertNull($metrics->value($b, 'target-current'));
    }

    #[TestWith([3])]
    #[TestWith([20])]
    public function testEntriesReadOneByOneAreThoseOfTheWholeWalk(int $reads)
    {
        [$styles, $root, $main, $paragraphs] = self::carousel();
        $whole = ContainerMetrics::collect($styles, $root, new \SplObjectStorage());
        ContainerMetrics::fingerprint($whole);

        $metrics = ContainerMetrics::collect($styles, $root, new \SplObjectStorage());
        foreach (\array_slice([...$paragraphs, $main], -$reads) as $element) {
            $this->assertSame(ContainerMetrics::values($whole[$element]), ContainerMetrics::values($metrics[$element]));
        }
        $this->assertSame(ContainerMetrics::fingerprint($whole), ContainerMetrics::fingerprint($metrics));
        $this->assertSame(['y'], $whole[$paragraphs[3]]['scroll']['snapped']);
        $this->assertSame([2], array_keys(array_filter(\array_map(static fn (\Dom\Element $paragraph): bool => $whole[$paragraph]['target-current'], $paragraphs))));
    }

    public function testACurrentTargetAmongMoreTargetsThanWalksTakesOneWalkOfEveryFragment()
    {
        [$styles, $root, , $paragraphs] = self::carousel();
        $map = ContainerMetrics::collect($styles, $root, new \SplObjectStorage());

        $this->assertFalse($map->value($paragraphs[0], 'target-current'));
        $metrics = (new \ReflectionProperty(ContainerMap::class, 'metrics'))->getValue($map);
        // Walking to each target of the group would take a walk per target
        $this->assertSame(1, (new \ReflectionProperty(ContainerMetrics::class, 'walks'))->getValue($metrics));
        $this->assertNotNull((new \ReflectionProperty(ContainerMetrics::class, 'all'))->getValue($metrics));
    }

    /**
     * A scroll container with a scroll marker group of 20 paragraphs, scrolled and moved by a lazy copy.
     *
     * @return array{\SplObjectStorage, Fragment, \Dom\Element, list<\Dom\Element>}
     */
    private static function carousel(): array
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><main>'.str_repeat('<p></p>', 20).'</main>');
        $main = $document->querySelector('main');
        $paragraphs = iterator_to_array($document->querySelectorAll('p'));
        $styles = new \SplObjectStorage();
        $styles[$main] = ['overflow' => 'auto', 'scroll-marker-group' => 'after'];
        $children = $markers = [];
        foreach ($paragraphs as $index => $paragraph) {
            $styles[$paragraph] = 0 === $index % 2 ? ['transition' => 'height 1s'] : [];
            $children[] = new Fragment($paragraph, new Rect(0.1, 20.3 * $index - 50, 300, 20.3), $styles[$paragraph]);
            $markers[] = new Fragment($paragraph, new Rect(10 * $index, 100, 10, 10), pseudoElement: 'scroll-marker');
        }
        $children[] = new Fragment($main, new Rect(0, 100, 300, 10), [], null, $markers, pseudoElement: 'scroll-marker-group');
        $scroll = new ScrollGeometry(new Rect(0, 0, 300, 100), new Rect(0, -50, 300, 406), 0.0, 50.0, snapped: ['y' => [$paragraphs[3]]]);
        $root = LazyTranslation::translate(new Fragment($main, new Rect(0, 0, 300, 100), $styles[$main], null, $children, scroll: $scroll), 0.7, 0.2);

        return [$styles, $root, $main, $paragraphs];
    }
}
