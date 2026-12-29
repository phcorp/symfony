<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Animation;

/**
 * Interpolates 3D transforms like Chrome: rotations by their quaternions, and 4x4 matrices decomposed into perspective,
 * translation, rotation, skew and scale.
 *
 * Matrices are lists of 16 numbers in the order of matrix3d(), column by column.
 *
 * @internal
 */
final class TransformMatrix
{
    private const IDENTITY = [1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0];
    private const EPSILON = 1e-4;

    /**
     * The matrix of transform functions: the primitives of TypedInterpolation, their lengths in pixels, their angles in
     * degrees and none an infinite length.
     *
     * @param list<array{string, list<float>}> $functions
     *
     * @return list<float>|null
     */
    public static function of(array $functions): ?array
    {
        $matrix = self::IDENTITY;
        foreach ($functions as [$name, $numbers]) {
            if (null === $step = self::function($name, $numbers)) {
                return null;
            }
            $matrix = self::multiply($matrix, $step);
        }

        return array_all($matrix, static fn (float $value): bool => is_finite($value)) ? $matrix : null;
    }

    public static function is2d(array $matrix): bool
    {
        return [0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 1.0] === [$matrix[2], $matrix[3], $matrix[6], $matrix[7], $matrix[8], $matrix[9], $matrix[10], $matrix[11], $matrix[14], $matrix[15]];
    }

    /**
     * The matrix between two others, null when one of them does not decompose (a discrete change).
     *
     * @return list<float>|null
     */
    public static function interpolate(array $from, array $to, float $t): ?array
    {
        if (null === ($a = self::decompose($from)) || null === ($b = self::decompose($to))) {
            return null;
        }
        $mix = static fn (array $x, array $y): array => \array_map(static fn (float $p, float $q): float => $p + ($q - $p) * $t, $x, $y);

        return self::compose($mix($a[0], $b[0]), $mix($a[1], $b[1]), self::slerpQuaternions($a[2], $b[2], $t), $mix($a[3], $b[3]), $mix($a[4], $b[4]));
    }

    /**
     * The rotation between two others given by an axis and an angle in degrees, like Chrome: the angle interpolates about
     * a common axis, and the quaternions otherwise.
     *
     * @param array{float, float, float, float} $from
     * @param array{float, float, float, float} $to
     *
     * @return array{float, float, float, float} A unit axis and an angle
     */
    public static function slerp(array $from, array $to, float $t): array
    {
        if (null !== $common = self::commonAxis($from, $to)) {
            return [...$common[0], $common[1] + ($common[2] - $common[1]) * $t];
        }
        [$x, $y, $z, $w] = self::slerpQuaternions(self::quaternion($from), self::quaternion($to), $t);
        $length = sqrt($x * $x + $y * $y + $z * $z);

        return $length > 0.0 ? [$x / $length, $y / $length, $z / $length, rad2deg(2 * acos(max(-1.0, min(1.0, $w))))] : [0.0, 0.0, 1.0, 0.0];
    }

    /**
     * @param list<float> $numbers
     *
     * @return list<float>|null
     */
    private static function function(string $name, array $numbers): ?array
    {
        $count = \count($numbers);
        $matrix = self::IDENTITY;
        switch ($name) {
            case 'translate':
                [$matrix[12], $matrix[13], $matrix[14]] = [$numbers[0], $numbers[1], $numbers[2] ?? 0.0];

                return $matrix;
            case 'scale':
                [$matrix[0], $matrix[5], $matrix[10]] = [$numbers[0], $numbers[1], $numbers[2] ?? 1.0];

                return $matrix;
            case 'rotate':
                return self::rotation(0.0, 0.0, 1.0, $numbers[0]);
            case 'rotate3d':
                return self::rotation(...$numbers);
            case 'skew':
                [$matrix[4], $matrix[1]] = [tan(deg2rad($numbers[0])), tan(deg2rad($numbers[1]))];

                return $matrix;
            case 'perspective':
                // perspective(none) is the identity, and a perspective is at least a pixel
                $matrix[11] = is_finite($numbers[0]) ? -1 / max(1.0, $numbers[0]) : 0.0;

                return $matrix;
            case 'matrix':
                [$matrix[0], $matrix[1], $matrix[4], $matrix[5], $matrix[12], $matrix[13]] = $numbers;

                return $matrix;
            case 'matrix3d':
                return 16 === $count ? $numbers : null;
        }

        return null;
    }

    /**
     * @return list<float>
     */
    private static function rotation(float $x, float $y, float $z, float $angle): array
    {
        $length = sqrt($x * $x + $y * $y + $z * $z);
        if (0.0 === $length) {
            return self::IDENTITY;
        }
        [$x, $y, $z] = [$x / $length, $y / $length, $z / $length];
        $sc = sin(deg2rad($angle) / 2) * cos(deg2rad($angle) / 2);
        $sq = sin(deg2rad($angle) / 2) ** 2;

        return [
            1 - 2 * ($y * $y + $z * $z) * $sq, 2 * ($x * $y * $sq + $z * $sc), 2 * ($x * $z * $sq - $y * $sc), 0.0,
            2 * ($x * $y * $sq - $z * $sc), 1 - 2 * ($x * $x + $z * $z) * $sq, 2 * ($y * $z * $sq + $x * $sc), 0.0,
            2 * ($x * $z * $sq + $y * $sc), 2 * ($y * $z * $sq - $x * $sc), 1 - 2 * ($x * $x + $y * $y) * $sq, 0.0,
            0.0, 0.0, 0.0, 1.0,
        ];
    }

    /**
     * @return list<float>
     */
    private static function multiply(array $a, array $b): array
    {
        $product = [];
        for ($column = 0; $column < 4; ++$column) {
            for ($row = 0; $row < 4; ++$row) {
                $product[] = $a[$row] * $b[4 * $column] + $a[4 + $row] * $b[4 * $column + 1] + $a[8 + $row] * $b[4 * $column + 2] + $a[12 + $row] * $b[4 * $column + 3];
            }
        }

        return $product;
    }

    /**
     * Unmatrix of CSS Transforms 2, with Chrome's quaternion of the rotation.
     *
     * @return array{list<float>, list<float>, list<float>, list<float>, list<float>}|null The perspective, translation, quaternion, skew (xy, xz, yz) and scale
     */
    private static function decompose(array $matrix): ?array
    {
        if (0.0 === $matrix[15]) {
            return null;
        }
        $finite = static fn (array $values): bool => array_all($values, static fn (float $value): bool => is_finite($value));
        $matrix = \array_map(static fn (float $value): float => $value / $matrix[15], $matrix);
        if (!$finite($matrix)) {
            return null;
        }
        $upper = $matrix;
        [$upper[3], $upper[7], $upper[11], $upper[15]] = [0.0, 0.0, 0.0, 1.0];
        if (null === $inverse = self::inverse($upper)) {
            return null;
        }
        $perspective = [0.0, 0.0, 0.0, 1.0];
        if (0.0 !== $matrix[3] || 0.0 !== $matrix[7] || 0.0 !== $matrix[11]) {
            // The bottom row times the inverse of the matrix without it
            $bottom = [$matrix[3], $matrix[7], $matrix[11], $matrix[15]];
            for ($i = 0; $i < 4; ++$i) {
                $perspective[$i] = $bottom[0] * $inverse[4 * $i] + $bottom[1] * $inverse[4 * $i + 1] + $bottom[2] * $inverse[4 * $i + 2] + $bottom[3] * $inverse[4 * $i + 3];
            }
            if (!$finite($perspective)) {
                return null;
            }
        }
        $translation = [$matrix[12], $matrix[13], $matrix[14]];
        $rows = [[$matrix[0], $matrix[1], $matrix[2]], [$matrix[4], $matrix[5], $matrix[6]], [$matrix[8], $matrix[9], $matrix[10]]];
        $dot = static fn (array $u, array $v): float => $u[0] * $v[0] + $u[1] * $v[1] + $u[2] * $v[2];
        $combine = static fn (array $u, array $v, float $k): array => [$u[0] + $k * $v[0], $u[1] + $k * $v[1], $u[2] + $k * $v[2]];
        // A scale that underflows to 0 or overflows leaves no rotation to normalize: the change is discrete, like in 2D
        $scale = [];
        $skew = [];
        if (!(($scale[0] = sqrt($dot($rows[0], $rows[0]))) > 0.0) || !is_finite($scale[0])) {
            return null;
        }
        $rows[0] = \array_map(static fn (float $value): float => $value / $scale[0], $rows[0]);
        $skew[0] = $dot($rows[0], $rows[1]);
        $rows[1] = $combine($rows[1], $rows[0], -$skew[0]);
        if (!(($scale[1] = sqrt($dot($rows[1], $rows[1]))) > 0.0) || !is_finite($scale[1])) {
            return null;
        }
        $rows[1] = \array_map(static fn (float $value): float => $value / $scale[1], $rows[1]);
        $skew[0] /= $scale[1];
        $skew[1] = $dot($rows[0], $rows[2]);
        $rows[2] = $combine($rows[2], $rows[0], -$skew[1]);
        $skew[2] = $dot($rows[1], $rows[2]);
        $rows[2] = $combine($rows[2], $rows[1], -$skew[2]);
        if (!(($scale[2] = sqrt($dot($rows[2], $rows[2]))) > 0.0) || !is_finite($scale[2])) {
            return null;
        }
        $rows[2] = \array_map(static fn (float $value): float => $value / $scale[2], $rows[2]);
        $skew[1] /= $scale[2];
        $skew[2] /= $scale[2];
        // A flipped coordinate system negates the scale
        $cross = [$rows[1][1] * $rows[2][2] - $rows[1][2] * $rows[2][1], $rows[1][2] * $rows[2][0] - $rows[1][0] * $rows[2][2], $rows[1][0] * $rows[2][1] - $rows[1][1] * $rows[2][0]];
        if ($dot($rows[0], $cross) < 0) {
            $scale = \array_map(static fn (float $value): float => -$value, $scale);
            $rows = \array_map(static fn (array $row): array => \array_map(static fn (float $value): float => -$value, $row), $rows);
        }

        return [$perspective, $translation, self::rotationQuaternion($rows), $skew, $scale];
    }

    /**
     * The quaternion of an orthonormal matrix, like Chrome rather than the spec, whose signs are wrong when the matrix has
     * zeros off its diagonal.
     *
     * @return list<float>
     */
    private static function rotationQuaternion(array $rows): array
    {
        // $q[a][b] is row a, column b of the rotation
        $q = [[$rows[0][0], $rows[1][0], $rows[2][0]], [$rows[0][1], $rows[1][1], $rows[2][1]], [$rows[0][2], $rows[1][2], $rows[2][2]]];
        $trace = $q[0][0] + $q[1][1] + $q[2][2];
        if ($trace > 0) {
            $r = sqrt(1 + $trace);
            $s = 0.5 / $r;

            return [($q[2][1] - $q[1][2]) * $s, ($q[0][2] - $q[2][0]) * $s, ($q[1][0] - $q[0][1]) * $s, 0.5 * $r];
        }
        if ($q[0][0] > $q[1][1] && $q[0][0] > $q[2][2]) {
            $r = sqrt(1 + $q[0][0] - $q[1][1] - $q[2][2]);
            $s = 0.5 / $r;

            return [0.5 * $r, ($q[0][1] + $q[1][0]) * $s, ($q[0][2] + $q[2][0]) * $s, ($q[2][1] - $q[1][2]) * $s];
        }
        if ($q[1][1] > $q[2][2]) {
            $r = sqrt(1 - $q[0][0] + $q[1][1] - $q[2][2]);
            $s = 0.5 / $r;

            return [($q[0][1] + $q[1][0]) * $s, 0.5 * $r, ($q[1][2] + $q[2][1]) * $s, ($q[0][2] - $q[2][0]) * $s];
        }
        $r = sqrt(1 - $q[0][0] - $q[1][1] + $q[2][2]);
        $s = 0.5 / $r;

        return [($q[0][2] + $q[2][0]) * $s, ($q[1][2] + $q[2][1]) * $s, 0.5 * $r, ($q[1][0] - $q[0][1]) * $s];
    }

    /**
     * The matrix of perspective × translation × rotation × skew × scale.
     *
     * @return list<float>
     */
    private static function compose(array $perspective, array $translation, array $quaternion, array $skew, array $scale): array
    {
        $matrix = self::IDENTITY;
        [$matrix[3], $matrix[7], $matrix[11], $matrix[15]] = $perspective;
        $translate = self::IDENTITY;
        [$translate[12], $translate[13], $translate[14]] = $translation;
        [$x, $y, $z, $w] = $quaternion;
        $rotation = [
            1 - 2 * ($y * $y + $z * $z), 2 * ($x * $y + $z * $w), 2 * ($x * $z - $y * $w), 0.0,
            2 * ($x * $y - $z * $w), 1 - 2 * ($x * $x + $z * $z), 2 * ($y * $z + $x * $w), 0.0,
            2 * ($x * $z + $y * $w), 2 * ($y * $z - $x * $w), 1 - 2 * ($x * $x + $y * $y), 0.0,
            0.0, 0.0, 0.0, 1.0,
        ];
        $shear = self::IDENTITY;
        [$shear[4], $shear[8], $shear[9]] = $skew;
        $scaling = self::IDENTITY;
        [$scaling[0], $scaling[5], $scaling[10]] = $scale;
        $matrix = self::multiply(self::multiply(self::multiply(self::multiply($matrix, $translate), $rotation), $shear), $scaling);

        return \array_map(static fn (float $value): float => abs($value) < 1e-12 ? 0.0 : $value, $matrix);
    }

    /**
     * @return list<float>|null
     */
    private static function inverse(array $m): ?array
    {
        // The cofactors, then the determinant
        $inverse = [
            $m[5] * $m[10] * $m[15] - $m[5] * $m[11] * $m[14] - $m[9] * $m[6] * $m[15] + $m[9] * $m[7] * $m[14] + $m[13] * $m[6] * $m[11] - $m[13] * $m[7] * $m[10],
            -$m[1] * $m[10] * $m[15] + $m[1] * $m[11] * $m[14] + $m[9] * $m[2] * $m[15] - $m[9] * $m[3] * $m[14] - $m[13] * $m[2] * $m[11] + $m[13] * $m[3] * $m[10],
            $m[1] * $m[6] * $m[15] - $m[1] * $m[7] * $m[14] - $m[5] * $m[2] * $m[15] + $m[5] * $m[3] * $m[14] + $m[13] * $m[2] * $m[7] - $m[13] * $m[3] * $m[6],
            -$m[1] * $m[6] * $m[11] + $m[1] * $m[7] * $m[10] + $m[5] * $m[2] * $m[11] - $m[5] * $m[3] * $m[10] - $m[9] * $m[2] * $m[7] + $m[9] * $m[3] * $m[6],
            -$m[4] * $m[10] * $m[15] + $m[4] * $m[11] * $m[14] + $m[8] * $m[6] * $m[15] - $m[8] * $m[7] * $m[14] - $m[12] * $m[6] * $m[11] + $m[12] * $m[7] * $m[10],
            $m[0] * $m[10] * $m[15] - $m[0] * $m[11] * $m[14] - $m[8] * $m[2] * $m[15] + $m[8] * $m[3] * $m[14] + $m[12] * $m[2] * $m[11] - $m[12] * $m[3] * $m[10],
            -$m[0] * $m[6] * $m[15] + $m[0] * $m[7] * $m[14] + $m[4] * $m[2] * $m[15] - $m[4] * $m[3] * $m[14] - $m[12] * $m[2] * $m[7] + $m[12] * $m[3] * $m[6],
            $m[0] * $m[6] * $m[11] - $m[0] * $m[7] * $m[10] - $m[4] * $m[2] * $m[11] + $m[4] * $m[3] * $m[10] + $m[8] * $m[2] * $m[7] - $m[8] * $m[3] * $m[6],
            $m[4] * $m[9] * $m[15] - $m[4] * $m[11] * $m[13] - $m[8] * $m[5] * $m[15] + $m[8] * $m[7] * $m[13] + $m[12] * $m[5] * $m[11] - $m[12] * $m[7] * $m[9],
            -$m[0] * $m[9] * $m[15] + $m[0] * $m[11] * $m[13] + $m[8] * $m[1] * $m[15] - $m[8] * $m[3] * $m[13] - $m[12] * $m[1] * $m[11] + $m[12] * $m[3] * $m[9],
            $m[0] * $m[5] * $m[15] - $m[0] * $m[7] * $m[13] - $m[4] * $m[1] * $m[15] + $m[4] * $m[3] * $m[13] + $m[12] * $m[1] * $m[7] - $m[12] * $m[3] * $m[5],
            -$m[0] * $m[5] * $m[11] + $m[0] * $m[7] * $m[9] + $m[4] * $m[1] * $m[11] - $m[4] * $m[3] * $m[9] - $m[8] * $m[1] * $m[7] + $m[8] * $m[3] * $m[5],
            -$m[4] * $m[9] * $m[14] + $m[4] * $m[10] * $m[13] + $m[8] * $m[5] * $m[14] - $m[8] * $m[6] * $m[13] - $m[12] * $m[5] * $m[10] + $m[12] * $m[6] * $m[9],
            $m[0] * $m[9] * $m[14] - $m[0] * $m[10] * $m[13] - $m[8] * $m[1] * $m[14] + $m[8] * $m[2] * $m[13] + $m[12] * $m[1] * $m[10] - $m[12] * $m[2] * $m[9],
            -$m[0] * $m[5] * $m[14] + $m[0] * $m[6] * $m[13] + $m[4] * $m[1] * $m[14] - $m[4] * $m[2] * $m[13] - $m[12] * $m[1] * $m[6] + $m[12] * $m[2] * $m[5],
            $m[0] * $m[5] * $m[10] - $m[0] * $m[6] * $m[9] - $m[4] * $m[1] * $m[10] + $m[4] * $m[2] * $m[9] + $m[8] * $m[1] * $m[6] - $m[8] * $m[2] * $m[5],
        ];
        $determinant = $m[0] * $inverse[0] + $m[1] * $inverse[4] + $m[2] * $inverse[8] + $m[3] * $inverse[12];
        if (0.0 === $determinant || !is_finite($determinant)) {
            return null;
        }

        return \array_map(static fn (float $value): float => $value / $determinant, $inverse);
    }

    /**
     * @return list<float>
     */
    private static function slerpQuaternions(array $a, array $b, float $t): array
    {
        $product = max(-1.0, min(1.0, $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2] + $a[3] * $b[3]));
        // Like Chrome, the rotation takes the short arc: a quaternion and its opposite are the same rotation
        if ($product < 0.0) {
            $a = \array_map(static fn (float $value): float => -$value, $a);
            $product = -$product;
        }
        // Quaternions facing the same way stay the first one
        if (abs($product - 1) < 1e-5) {
            return $a;
        }
        $theta = acos($product);
        $w = sin($t * $theta) / sqrt(1 - $product * $product);
        $s = cos($t * $theta) - $product * $w;

        return [$s * $a[0] + $w * $b[0], $s * $a[1] + $w * $b[1], $s * $a[2] + $w * $b[2], $s * $a[3] + $w * $b[3]];
    }

    /**
     * @return list<float>
     */
    private static function quaternion(array $rotation): array
    {
        [$x, $y, $z, $angle] = $rotation;
        $length = sqrt($x * $x + $y * $y + $z * $z);
        if ($length < 1e-5) {
            return [0.0, 0.0, 0.0, 1.0];
        }
        $scale = sin(deg2rad($angle) / 2) / $length;

        return [$scale * $x, $scale * $y, $scale * $z, cos(deg2rad($angle) / 2)];
    }

    /**
     * The unit axis of two rotations about a same axis, and their angles: a rotation of no angle is about any axis.
     *
     * @return array{list<float>, float, float}|null
     */
    private static function commonAxis(array $a, array $b): ?array
    {
        $length = static fn (array $r): float => sqrt($r[0] * $r[0] + $r[1] * $r[1] + $r[2] * $r[2]);
        $unit = static fn (array $r): array => [$r[0] / $length($r), $r[1] / $length($r), $r[2] / $length($r)];
        $zeroA = $length($a) < self::EPSILON || abs($a[3]) < self::EPSILON;
        $zeroB = $length($b) < self::EPSILON || abs($b[3]) < self::EPSILON;
        if ($zeroA && $zeroB) {
            return [[0.0, 0.0, 1.0], 0.0, 0.0];
        }
        if ($zeroA || $zeroB) {
            return [$unit($zeroA ? $b : $a), $zeroA ? 0.0 : $a[3], $zeroB ? 0.0 : $b[3]];
        }
        $dot = $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2];
        if ($dot < 0 || abs(1 - $dot * $dot / ($length($a) ** 2 * $length($b) ** 2)) > self::EPSILON) {
            return null;
        }

        return [$unit($a), $a[3], $b[3]];
    }
}
