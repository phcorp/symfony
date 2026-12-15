<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;

#[RequiresPhpExtension('gd')]
final class ImageShapeBudgetTest extends TestCase
{
    public function testRepeatedSourceWorkIsBoundedAndTheNextLayoutResetsTheAllowance()
    {
        $image = imagecreatetruecolor(1, 1000000);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        ob_start();
        imagepng($image);
        $data = ob_get_clean();
        unset($image);
        $reads = 0;
        $resources = new ResourceCollection(new ResourceLoader(static function (string $url) use (&$reads, $data): string {
            ++$reads;

            return $data;
        }));
        $engine = new LayoutEngine(new MonospaceTextMeasurer(), null, [], 'light', null, null, $resources);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>A</p>');
        $many = $this->root($document, 17, '1px', '1000000px');
        $this->assertSame(17.0, $this->textX($engine->layout($many, 240, 300)));
        $this->assertSame(0.0, $this->textX($engine->layout($this->root($document, 1, '1px', '1000000px'), 240, 300)));
        $this->assertSame(17.0, $this->textX($engine->layout($many, 240, 300)));
        $this->assertSame(1, $reads);
    }

    public function testExplicitResamplingWorkIsAlsoChargedBeforeAllocation()
    {
        $image = imagecreatetruecolor(1, 1);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        ob_start();
        imagepng($image);
        $data = ob_get_clean();
        $resources = new ResourceCollection(new ResourceLoader(static fn (string $url): string => $data));
        $engine = new LayoutEngine(new MonospaceTextMeasurer(), new TerminalLayoutMetrics(), [], 'light', null, null, $resources);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>A</p>');
        $this->assertSame(72072.0, $this->textX($engine->layout($this->root($document, 9, '8000px', '16000px'), 80000, 300)));
    }

    public function testInterruptedRootLayoutDoesNotSpendTheNextLayoutsAllowance()
    {
        $image = imagecreatetruecolor(1, 1000000);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        ob_start();
        imagepng($image);
        $data = ob_get_clean();
        unset($image);
        $reads = 0;
        $resources = new ResourceCollection(new ResourceLoader(static function (string $url) use (&$reads, $data): string {
            ++$reads;

            return $data;
        }));
        $measurer = new class implements \Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface {
            public bool $fail = true;

            public function measure(string $text, \Symfony\Component\HtmlRenderer\Font\FontStyle $font): \Symfony\Component\HtmlRenderer\Font\TextMetrics
            {
                if ($this->fail && 'A' === $text) {
                    throw new \RuntimeException('Interrupted text measurement.');
                }

                return (new MonospaceTextMeasurer())->measure($text, $font);
            }
        };
        $engine = new LayoutEngine($measurer, null, [], 'light', null, null, $resources);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>A</p>');
        try {
            $engine->layout($this->root($document, 17, '1px', '1000000px'), 240, 300);
            $this->fail('The measurement callback did not run.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Interrupted text measurement.', $error->getMessage());
        }
        $this->assertSame(1, $reads);
        $measurer->fail = false;
        $this->assertSame(0.0, $this->textX($engine->layout($this->root($document, 1, '1px', '1000000px'), 240, 300)));
    }

    private function root(\Dom\HTMLDocument $document, int $count, string $width, string $height): Box
    {
        $children = [];
        for ($i = 0; $i < $count; ++$i) {
            $children[] = new Box($document->createElement('div'), 'block', ['float' => 'left', 'width' => $width, 'height' => $height, 'shape-outside' => 'url(memory:alpha)']);
        }
        $children[] = new Box($document->querySelector('p')->firstChild, 'inline', [], [], 'A');

        return new Box($document->documentElement, 'block', ['font-size' => '16px', 'line-height' => '16px'], $children);
    }

    private function textX(Fragment $fragment): float
    {
        if ('A' === $fragment->text) {
            return $fragment->bounds->x;
        }
        foreach ($fragment->children as $child) {
            if (null !== $child->text || $child->children) {
                return $this->textX($child);
            }
        }
        throw new \LogicException('Text fragment is missing.');
    }
}
