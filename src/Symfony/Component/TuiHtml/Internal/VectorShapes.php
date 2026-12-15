<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Internal;

use Symfony\Component\HtmlRenderer\Vector\Geometry;
use Symfony\Component\HtmlRenderer\Vector\SvgDocument;

/**
 * @experimental
 *
 * @internal
 */
final class VectorShapes
{
    /**
     * @return list<array{points: list<array{float, float}>, closed: bool}>|null
     */
    public static function rect(float $x, float $y, float $width, float $height, ?string $rx, ?string $ry, float $boxWidth, float $boxHeight): ?array
    {
        if ($width <= 0 || $height <= 0) {
            return null;
        }
        // A missing radius is the other one, each at most half the side
        $radiusX = null !== $rx && 'auto' !== strtolower(trim($rx)) ? SvgDocument::length($rx, $boxWidth) : null;
        $radiusY = null !== $ry && 'auto' !== strtolower(trim($ry)) ? SvgDocument::length($ry, $boxHeight) : null;
        $radiusX = min($width / 2, max(0.0, $radiusX ?? $radiusY ?? 0.0));
        $radiusY = min($height / 2, max(0.0, $radiusY ?? $radiusX));
        if ($radiusX <= 0 || $radiusY <= 0) {
            return [['points' => [[$x, $y], [$x + $width, $y], [$x + $width, $y + $height], [$x, $y + $height]], 'closed' => true]];
        }
        $points = [];
        foreach ([[$x + $width - $radiusX, $y + $radiusY, -90], [$x + $width - $radiusX, $y + $height - $radiusY, 0], [$x + $radiusX, $y + $height - $radiusY, 90], [$x + $radiusX, $y + $radiusY, 180]] as [$cx, $cy, $from]) {
            for ($step = 0; $step <= 8; ++$step) {
                $angle = deg2rad($from + $step * 90 / 8);
                $points[] = [$cx + $radiusX * cos($angle), $cy + $radiusY * sin($angle)];
            }
        }

        return [['points' => $points, 'closed' => true]];
    }

    /**
     * @return list<array{points: list<array{float, float}>, closed: bool}>|null
     */
    public static function ellipse(float $cx, float $cy, float $rx, float $ry): ?array
    {
        if ($rx <= 0 || $ry <= 0) {
            return null;
        }
        $steps = max(16, min(128, (int) ceil(max($rx, $ry))));
        $points = [];
        for ($step = 0; $step < $steps; ++$step) {
            $angle = 2 * \M_PI * $step / $steps;
            $points[] = [$cx + $rx * cos($angle), $cy + $ry * sin($angle)];
        }

        return [['points' => $points, 'closed' => true]];
    }

    /**
     * @return list<array{points: list<array{float, float}>, closed: bool}>
     */
    public static function polyline(string $value, bool $closed, int $budget): array
    {
        $numbers = Geometry::numbers($value);
        $points = [];
        for ($i = 0; $i + 1 < \count($numbers) && \count($points) < $budget; $i += 2) {
            $points[] = [$numbers[$i], $numbers[$i + 1]];
        }

        return [['points' => $points, 'closed' => $closed]];
    }

    /**
     * The lengths of a stroke-dasharray, repeated once when their count is odd; null for none, or for a list that is
     * not valid or adds up to 0, which draws the stroke solid.
     *
     * @return list<float>|null
     */
    public static function dashes(string $value, float $reference): ?array
    {
        $value = trim($value);
        if ('' === $value || 'none' === strtolower($value)) {
            return null;
        }
        $dashes = [];
        foreach (preg_split('/\s*,\s*|\s+/', $value) ?: [] as $part) {
            if (!preg_match('/^(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?(?:%|px|em|rem|pt|pc|in|cm|mm)?$/i', $part) || \count($dashes) >= 64) {
                return null;
            }
            $dashes[] = SvgDocument::length($part, $reference);
        }
        if (array_sum($dashes) <= 0) {
            return null;
        }

        return 1 === \count($dashes) % 2 ? [...$dashes, ...$dashes] : $dashes;
    }

    /**
     * The box of the points of subpaths: left, top, right and bottom; null for one without area.
     *
     * @param list<array{points: list<array{float, float}>, closed: bool}> $subpaths
     *
     * @return array{float, float, float, float}|null
     */
    public static function bounds(array $subpaths): ?array
    {
        $points = array_merge(...array_column($subpaths, 'points'));
        if (!$points) {
            return null;
        }
        $xs = array_column($points, 0);
        $ys = array_column($points, 1);
        $box = [min($xs), min($ys), max($xs), max($ys)];

        return $box[2] > $box[0] && $box[3] > $box[1] ? $box : null;
    }

    /**
     * @param list<array{float, float}>                       $points
     * @param array{float, float, float, float, float, float} $matrix
     *
     * @return list<array{float, float}>
     */
    public static function transform(array $points, array $matrix): array
    {
        return array_map(static fn (array $p) => [$matrix[0] * $p[0] + $matrix[2] * $p[1] + $matrix[4], $matrix[1] * $p[0] + $matrix[3] * $p[1] + $matrix[5]], $points);
    }

    /**
     * @param array{float, float, float, float}               $region
     * @param array{float, float, float, float, float, float} $matrix
     *
     * @return list<array{float, float}>
     */
    public static function corners(array $region, array $matrix): array
    {
        return self::transform([[$region[0], $region[1]], [$region[0] + $region[2], $region[1]], [$region[0] + $region[2], $region[1] + $region[3]], [$region[0], $region[1] + $region[3]]], $matrix);
    }

    /**
     * @param \Closure(string): ?string              $attribute
     * @param array{float, float, float, float}|null $box
     * @param array{float, float, float, float}      $viewBox
     *
     * @return array{float, float, float, float}
     */
    public static function region(\Closure $attribute, ?array $box, array $viewBox, ?string $position = null, ?string $size = null): array
    {
        if (null === $box) {
            return [SvgDocument::length($attribute('x') ?? $position, $viewBox[2]), SvgDocument::length($attribute('y') ?? $position, $viewBox[3]), SvgDocument::length($attribute('width') ?? $size, $viewBox[2]), SvgDocument::length($attribute('height') ?? $size, $viewBox[3])];
        }
        [$left, $top, $right, $bottom] = $box;

        return [$left + SvgDocument::length($attribute('x') ?? $position, 1.0) * ($right - $left), $top + SvgDocument::length($attribute('y') ?? $position, 1.0) * ($bottom - $top), SvgDocument::length($attribute('width') ?? $size, 1.0) * ($right - $left), SvgDocument::length($attribute('height') ?? $size, 1.0) * ($bottom - $top)];
    }

    /**
     * @return array{'meet'|'slice'|'none', array{float, float}}
     */
    public static function aspectRatio(string $value): array
    {
        $parts = preg_split('/\s+/', strtolower(trim($value)), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        if ('none' === ($parts[0] ?? null)) {
            return ['none', [0.5, 0.5]];
        }
        if (!preg_match('/^x(min|mid|max)y(min|mid|max)$/', $parts[0] ?? '', $m)) {
            return ['meet', [0.5, 0.5]];
        }
        $position = ['min' => 0.0, 'mid' => 0.5, 'max' => 1.0];

        return ['slice' === ($parts[1] ?? null) ? 'slice' : 'meet', [$position[$m[1]], $position[$m[2]]]];
    }

    /**
     * An angle in degrees, like the orient of a <marker>: a number, or with deg, grad, rad or turn; 0 when invalid.
     */
    public static function angle(string $value): float
    {
        if (!preg_match('/^([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)(deg|grad|rad|turn)?$/', $value, $m)) {
            return 0.0;
        }
        $angle = (float) $m[1] * ['' => 1.0, 'deg' => 1.0, 'grad' => 0.9, 'rad' => 180 / \M_PI, 'turn' => 360.0][$m[2] ?? ''];

        return is_finite($angle) ? fmod($angle, 360.0) : 0.0;
    }
}
