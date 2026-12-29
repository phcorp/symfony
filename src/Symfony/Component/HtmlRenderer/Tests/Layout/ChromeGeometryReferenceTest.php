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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Tests\BrowserReference\RecordedTextMeasurer;

/**
 * Compares the boxes of every element with an id with Chrome's, see ChromeGeometryCases.json and the --geometry-cases
 * mode of Tests/BrowserReference/regenerate.mjs.
 */
final class ChromeGeometryReferenceTest extends TestCase
{
    /** @var array{metrics: array<string, array<string, list<float>>>, runs: array<string, array<string, float>>} The measurements of all cases, kept once */
    private static array $measurements;

    #[DataProvider('cases')]
    public function testBoxesMatchChrome(string $html, array $case, ?string $extension = null)
    {
        if (null !== $extension && !\extension_loaded($extension)) {
            $this->markTestSkipped(\sprintf('The scene needs the "%s" extension.', $extension));
        }
        [$width, $height, $dpr] = $case['viewport'];
        $default = $case['defaultFont'];
        $font = new FontStyle($default['family'], $default['size'], $default['normalLineHeight'], $default['weight'], $default['direction'], $default['style']);
        $context = new RenderingContext($width, $height, new RecordedTextMeasurer(self::measurements()['metrics'], $case['normalMetrics'], ($case['runs'] ?? false) ? self::measurements()['runs'] : [], $case['advances'] ?? [], $case['emBoxes'] ?? false), null, null, $font, ['prefers-color-scheme' => 'light', 'prefers-reduced-motion' => 'reduce', 'resolution' => $dpr]);
        $result = new HtmlRenderer()->render($html, $context);
        $document = $result->getDocument();
        $root = $result->getBounds($document->getElementById('root') ?? $document->documentElement)[0];
        // Element.getClientRects() gives the bounding boxes of the transformed boxes, as painted
        $matrices = [];
        foreach ($result->getPaintedSteps() as $step) {
            if ($step['fragment']->node instanceof \Dom\Element && null === $step['fragment']->pseudoElement && null !== $id = $step['fragment']->node->getAttribute('id')) {
                $matrices[$id] ??= $step['matrix'];
            }
        }
        foreach ($case['boxes'] as $id => $expected) {
            // The border box of a list marker, recorded apart
            if (str_ends_with($id, '::marker')) {
                $bounds = $result->getBounds($document->getElementById(substr($id, 0, -8)), 'marker');
            } else {
                $element = $document->getElementById($id);
                // Element.getClientRects() leaves out the outside list marker
                $marker = $result->getBounds($element, 'marker');
                $bounds = array_filter($result->getBounds($element), static fn ($rect): bool => !\in_array($rect, $marker, false));
            }
            if (null !== $matrix = $matrices[$id] ?? null) {
                $bounds = \array_map(static fn (Rect $rect): Rect => self::transformed($matrix, $rect), $bounds);
            }
            $actual = array_values(\array_map(static fn ($rect): array => [$rect->x - $root->x, $rect->y - $root->y, $rect->width, $rect->height], $bounds));
            $this->assertCount(\count($expected), $actual, $id);
            foreach ($expected as $index => $rect) {
                foreach ($rect as $axis => $value) {
                    $this->assertEqualsWithDelta($value, $actual[$index][$axis], .02, \sprintf('%s rect %d: %s instead of %s', $id, $index, json_encode($actual[$index]), json_encode($rect)));
                }
            }
        }
    }

    /**
     * The bounding box of a rectangle through an affine matrix.
     */
    private static function transformed(array $matrix, Rect $rect): Rect
    {
        $xs = $ys = [];
        foreach ([[$rect->x, $rect->y], [$rect->x + $rect->width, $rect->y], [$rect->x, $rect->y + $rect->height], [$rect->x + $rect->width, $rect->y + $rect->height]] as [$x, $y]) {
            $xs[] = $matrix[0] * $x + $matrix[2] * $y + $matrix[4];
            $ys[] = $matrix[1] * $x + $matrix[3] * $y + $matrix[5];
        }

        return new Rect(min($xs), min($ys), max($xs) - min($xs), max($ys) - min($ys));
    }

    public static function cases(): iterable
    {
        $reference = self::reference();
        $scenes = array_column($reference['scenes'], null, 'name');
        foreach ($reference['cases'] as $case) {
            // A scene that needs an extension, as the dictionary line breaking of intl
            yield $case['name'].' '.$case['profile'] => [$scenes[$case['name']]['html'], $case, $scenes[$case['name']]['extension'] ?? null];
        }
    }

    /**
     * Not given with each case: PHPUnit exports the data of every case.
     */
    private static function measurements(): array
    {
        if (!isset(self::$measurements)) {
            $reference = self::reference();
            self::$measurements = ['metrics' => $reference['metrics'], 'runs' => RecordedTextMeasurer::runs($reference['runs'])];
        }

        return self::$measurements;
    }

    private static function reference(): array
    {
        return json_decode(file_get_contents(__DIR__.'/ChromeGeometryCases.json'), true, 512, \JSON_THROW_ON_ERROR);
    }
}
