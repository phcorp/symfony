<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Animation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Animation\TypedInterpolation;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Css\Length;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Paint\Transform;
use Symfony\Component\HtmlRenderer\RenderingContext;

/**
 * Compares the computed values of transitions and animations at given times with Chrome's, see
 * ChromeAnimationCases.json and the --animation-cases mode of Tests/BrowserReference/regenerate.mjs.
 *
 * Chrome serializes computed values its own way: transforms as matrices, colors as rgb(), lengths resolved. Values are
 * compared by what they mean: transforms by their matrices, colors by their channels, other values number by number.
 */
final class ChromeAnimationReferenceTest extends TestCase
{
    private const INITIAL = [
        'opacity' => '1', 'transform' => 'none', 'filter' => 'none', 'box-shadow' => 'none', 'text-shadow' => 'none', 'clip-path' => 'none',
        'translate' => 'none', 'rotate' => 'none', 'scale' => 'none', 'margin-top' => '0px', 'margin-left' => '0px', 'padding-top' => '0px',
        'padding-left' => '0px', 'visibility' => 'visible', 'z-index' => 'auto', 'top' => 'auto', 'left' => 'auto', 'letter-spacing' => 'normal', 'border-top-width' => '3px',
        'background-color' => 'transparent',
    ];

    #[DataProvider('scenes')]
    public function testComputedValuesMatchChrome(array $scene, array $expected)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><html><head><style>'.$scene['css'].'</style></head><body>'.$scene['html'].'</body></html>', new RenderingContext(390, 844));
        $document = $session->getDocument();
        $session->render();
        $items = [];
        foreach ($scene['events'] as $event) {
            $items[] = [$event['t'], 0, $event];
        }
        foreach ($scene['samples'] as $time) {
            $items[] = [$time, 1, null];
        }
        usort($items, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $now = 0;
        $sample = 0;
        foreach ($items as [$time, $kind, $event]) {
            if ($time > $now) {
                $session->advance(($time - $now) / 1000);
                $now = $time;
            }
            if (0 === $kind) {
                $element = $document->querySelector($event['sel']);
                if (isset($event['cls'])) {
                    $element->setAttribute('class', $event['cls']);
                }
                if (isset($event['style'])) {
                    $element->setAttribute('style', $event['style']);
                }
                if (isset($event['attr'])) {
                    null === $event['attr'][1] ? $element->removeAttribute($event['attr'][0]) : $element->setAttribute($event['attr'][0], $event['attr'][1]);
                }
                if (isset($event['html'])) {
                    // Like insertAdjacentHTML('beforeend'), which PHP 8.4 lacks
                    $holder = $document->createElement('div');
                    $holder->innerHTML = $event['html'];
                    while (null !== $holder->firstChild) {
                        $element->appendChild($holder->firstChild);
                    }
                }
                if (isset($event['call'])) {
                    $session->{$event['call']}($element);
                }
                if (isset($event['scroll'])) {
                    $session->scroll($element, $event['scroll'][0], $event['scroll'][1]);
                }
                $session->render();
                continue;
            }
            $result = $session->render();
            foreach ($scene['targets'] as $index => [$selector, $properties]) {
                $style = $result->getComputedStyle($document->querySelector($selector));
                foreach ($properties as $property) {
                    $chrome = $expected[$sample][$index][$property];
                    // A property that is not set has its initial value, the used width of an auto width
                    $actual = $style[$property] ?? ('width' === $property ? $result->getBounds($document->querySelector($selector))[0]->width.'px' : self::INITIAL[$property] ?? null);
                    $this->assertTrue(self::same($property, $chrome, $actual, $scene['percentBase'] ?? null), \sprintf('%s at %dms: %s is "%s", Chrome has "%s".', $selector, $time, $property, $actual ?? 'unset', $chrome));
                }
            }
            ++$sample;
        }
    }

    public static function scenes(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/ChromeAnimationCases.json'), true, flags: \JSON_THROW_ON_ERROR);
        foreach ($data['scenes'] as $scene) {
            yield $scene['name'] => [$scene, $data['records'][$scene['name']]];
        }
    }

    private static function same(string $property, string $chrome, ?string $actual, ?float $percentBase): bool
    {
        if (null === $actual) {
            return false;
        }
        if ('transform' === $property) {
            $pixels = static fn (string $value): ?float => preg_match('/^(-?[\d.]+(?:e[+-]?\d+)?)(px)?$/i', trim($value), $m) && ('' !== ($m[2] ?? '') || 0.0 === (float) $m[1]) ? (float) $m[1] : null;
            $matrix = static fn (string $value): ?array => 'none' === $value ? [1.0, 0.0, 0.0, 1.0, 0.0, 0.0] : Transform::resolve(['transform' => $value, 'transform-origin' => '0px 0px'], new Rect(0.0, 0.0, 0.0, 0.0), $pixels);
            [$a, $b] = [$matrix($chrome), $matrix($actual)];
            $tolerance = 1e-3;
            // 3D transforms by their 4x4 matrices, whose perspective entries are small and which painting flattens; the font of
            // the scenes is 16px
            if (null === $a || null === $b || preg_match('/(?:3d|z|rotate[xy]|perspective)\(/i', $chrome.$actual)) {
                $ems = static fn (string $value): string => preg_replace_callback('/(\d*\.?\d+)em\b/i', static fn (array $m): string => 16 * $m[1].'px', $value);
                [$a, $b] = [TypedInterpolation::matrixOf($ems($chrome)), TypedInterpolation::matrixOf($ems($actual))];
                $tolerance = 1e-5;
            }

            return null !== $a && null !== $b && array_all($a, static fn (float $value, int $i): bool => abs($value - $b[$i]) <= $tolerance * max(1.0, abs($value)));
        }
        if (\is_array($a = ColorValue::parse($chrome)) && \is_array($b = ColorValue::parse($actual))) {
            return array_all($a[0], static fn (float $channel, int $i): bool => abs($channel - $b[0][$i]) * 255 <= 1.01) && abs($a[1] - $b[1]) <= 0.01;
        }
        // Chrome serializes a value interpolated from the identity as functions, or a transparent shadow, at progress 0
        $chrome = self::identityless($property, $chrome);
        $actual = self::identityless($property, $actual);
        if (\in_array($property, ['box-shadow', 'text-shadow'], true)) {
            $layers = static fn (string $value): array => 'none' === $value ? [] : \array_map(self::shadowLayer(...), preg_split('/,(?![^(]*\))/', $value));
            [$a, $b] = [$layers($chrome), $layers($actual)];

            return \count($a) === \count($b) && array_all($a, static fn (array $layer, int $i): bool => self::same('color', $layer[0], $b[$i][0], null) && self::sameNumbers($layer[1], $b[$i][1]));
        }
        // A length that Chrome resolved, against the scene's percentage basis
        $resolve = static function (string $token) use ($percentBase): ?float {
            if (!preg_match('/^(-?[\d.]+(?:e[+-]?\d+)?)(px|%)?$/i', $token, $m)) {
                return null;
            }

            return '%' !== ($m[2] ?? '') ? (float) $m[1] : (null !== $percentBase ? (float) $m[1] * $percentBase / 100 : null);
        };
        if (preg_match('/^-?[\d.]+px$/', $chrome) && null !== $length = Length::evaluate($actual, $resolve)) {
            return abs($length - (float) $chrome) <= 0.011;
        }

        return self::sameNumbers($chrome, $actual);
    }

    private static function identityless(string $property, string $value): string
    {
        $value = trim($value);
        if ('filter' === $property) {
            $kept = trim(preg_replace('/\b(?:(?:blur|hue-rotate|grayscale|invert|sepia)\((?:0|0px|0deg)\)|(?:brightness|contrast|opacity|saturate)\(1\))/', '', $value) ?? $value);

            return '' === $kept ? 'none' : $value;
        }
        if ('clip-path' === $property && preg_match('/^inset\(([^)]*?)(?: round 0px)?\)$/', $value, $m)) {
            $x = explode(' ', $m[1]);
            $sides = \array_map(static fn (string $side): string => preg_replace('/^0(?:px|%)?$/', '0', $side) ?? $side, [$x[0], $x[1] ?? $x[0], $x[2] ?? $x[0], $x[3] ?? $x[1] ?? $x[0]]);

            return 'inset('.implode(' ', $sides).')';
        }
        if ('translate' === $property) {
            return 'none' === $value ? '0px' : preg_replace('/(?: 0(?:px|%)?)+$/', '', $value) ?? $value;
        }
        if ('normal' === $value && \in_array($property, ['letter-spacing', 'word-spacing'], true)) {
            return '0px';
        }
        if ('none' === $value && \in_array($property, ['rotate', 'scale'], true)) {
            return 'rotate' === $property ? '0deg' : '1';
        }
        // Chrome leaves out a scale of 1 in z, then one in y that is the one in x
        if ('scale' === $property && preg_match('/^(\S+)(?: (\S+))?(?: 1)?$/', $value, $m)) {
            return $m[1] === ($m[2] ?? $m[1]) ? $m[1] : $m[1].' '.$m[2];
        }
        // A rotation of no angle is about any axis
        if ('rotate' === $property && preg_match('/(?:^|\s)-?0(?:\.0+)?deg$/', $value)) {
            return '0deg';
        }
        if (\in_array($property, ['box-shadow', 'text-shadow'], true)) {
            $kept = array_filter(preg_split('/,(?![^(]*\))/', $value), static fn (string $layer): bool => !preg_match('/^\s*rgba\(0, 0, 0, 0\)(?: 0px)+\s*$/', $layer));

            return $kept ? implode(',', $kept) : 'none';
        }

        return $value;
    }

    /**
     * @return array{string, string} The color of a shadow and its lengths
     */
    private static function shadowLayer(string $layer): array
    {
        $color = 'currentcolor';
        $lengths = [];
        foreach (preg_split('/\s+(?![^(]*\))/', trim($layer)) as $part) {
            if (preg_match('/^-?[\d.]+(?:px)?$/', $part)) {
                $lengths[] = $part;
            } else {
                $color = $part;
            }
        }

        return [$color, implode(' ', array_pad($lengths, 4, '0px'))];
    }

    private static function sameNumbers(string $chrome, string $actual): bool
    {
        $pattern = '/-?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?/i';
        // A 0 needs no unit
        $unitless = static fn (string $value): string => preg_replace('/(?<![\w.])(-?0)(?:px|deg|%)/', '$1', $value) ?? $value;
        $shape = static fn (string $value): string => strtolower(preg_replace(['/\s*,\s*/', '/\s+/'], [',', ' '], preg_replace($pattern, '#', $value) ?? $value) ?? $value);
        [$chrome, $actual] = [$unitless($chrome), $unitless($actual)];
        if ($shape($chrome) !== $shape($actual)) {
            return false;
        }
        preg_match_all($pattern, $chrome, $a);
        preg_match_all($pattern, $actual, $b);

        return \count($a[0]) === \count($b[0]) && array_all($a[0], static fn (string $number, int $i): bool => abs((float) $number - (float) $b[0][$i]) <= 0.011 + 1e-4 * abs((float) $number));
    }
}
