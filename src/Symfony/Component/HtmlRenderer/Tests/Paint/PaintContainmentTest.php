<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Tests\BrowserReference\SolidPaintSampler;

final class PaintContainmentTest extends TestCase
{
    #[DataProvider('nativeCases')]
    public function testPaintClippingMatchesChrome(array $scene, array $reference, array $points)
    {
        [$width, $height] = $reference['viewport'];
        $session = new HtmlRenderer()->createSession($scene['html'], new RenderingContext($width, $height));
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $host = $session->getDocument()->getElementById('host');
        $bounds = $result->getBounds($host)[0];
        $this->assertSame(\array_map(\floatval(...), $reference['bounds']), [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        foreach ($points as $index => [$x, $y]) {
            $this->assertSame($reference['pixels'][$index], SolidPaintSampler::sample($result->getDisplayList(), $x, $y));
        }
        $this->assertSame($source, $session->getDocument()->saveHtml());
        $this->assertSame($result, $session->render());
    }

    #[DataProvider('nativeCases')]
    public function testHitClippingMatchesChrome(array $scene, array $reference, array $points)
    {
        [$width, $height] = $reference['viewport'];
        $session = new HtmlRenderer()->createSession($scene['html'], new RenderingContext($width, $height));
        $result = $session->render();
        foreach ($points as $index => [$x, $y]) {
            $element = $result->getElementAt($x, $y);
            $this->assertNotNull($element);
            $this->assertSame($reference['hits'][$index], $element->id ?: $element->localName);
        }
    }

    #[DataProvider('displayTypes')]
    public function testPaintContainmentAppliesToTheBoxType(string $display, bool $clipped)
    {
        $child = new Fragment(null, new Rect(0, 0, 40, 20), ['display' => 'block', 'background-color' => 'red']);
        $root = new Fragment(null, new Rect(0, 0, 20, 20), ['display' => $display, 'contain' => 'paint'], null, [$child]);
        $this->assertSame($clipped ? [255, 255, 255, 255] : [255, 0, 0, 255], SolidPaintSampler::sample(new Painter()->paint($root), 30, 5));
    }

    public function testTextFragmentsDoNotOwnTheirInheritedContainment()
    {
        $text = new Fragment(null, new Rect(0, 0, 20, 20), ['display' => 'block', 'contain' => 'paint'], 'X');
        $this->assertSame([], array_values(array_filter(new Painter()->paint($text)->getOperations(), static fn (array $operation): bool => 'push-clip' === $operation['type'])));
    }

    #[DataProvider('containmentKeywords')]
    public function testPaintContainmentKeepsDescendantStackingInsideItsContext(string $contain)
    {
        $child = new Fragment(null, new Rect(0, 0, 20, 20), ['position' => 'relative', 'z-index' => '9', 'background-color' => 'red']);
        $host = new Fragment(null, new Rect(0, 0, 20, 20), ['display' => 'block', 'contain' => $contain], null, [$child]);
        $sibling = new Fragment(null, new Rect(0, 0, 20, 20), ['position' => 'relative', 'z-index' => '1', 'background-color' => 'blue']);
        $root = new Fragment(null, new Rect(0, 0, 20, 20), [], null, [$host, $sibling]);
        $this->assertSame([0, 0, 255, 255], SolidPaintSampler::sample(new Painter()->paint($root), 5, 5));
    }

    public static function containmentKeywords(): iterable
    {
        yield 'lowercase' => ['paint'];
        yield 'uppercase' => ['PAINT'];
    }

    public static function displayTypes(): iterable
    {
        foreach (['block', 'inline-block', 'table', 'table-cell'] as $display) {
            yield $display => [$display, true];
        }
        foreach (['inline', 'table-row', 'table-row-group', 'ruby', 'ruby-text'] as $display) {
            yield $display => [$display, false];
        }
    }

    public static function nativeCases(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/PaintContainmentNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        $scenes = array_column($data['scenes'], null, 'name');
        foreach ($data['records'] as $index => $record) {
            yield $record['name'].' '.$index => [$scenes[$record['name']], $record, $data['points']];
        }
    }
}
