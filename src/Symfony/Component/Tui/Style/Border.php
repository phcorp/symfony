<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Style;

use Symfony\Component\Tui\Exception\InvalidArgumentException;

/**
 * Represents border values like CSS border.
 *
 * Supports 1, 2, 3, or 4 values:
 * - 1 value:  all sides
 * - 2 values: top/bottom, left/right
 * - 3 values: top, left/right, bottom
 * - 4 values: top, right, bottom, left
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class Border
{
    private const DEFAULT_PATTERN = BorderPattern::NORMAL;

    public readonly int $top;
    public readonly int $right;
    public readonly int $bottom;
    public readonly int $left;

    public readonly BorderPattern $pattern;
    public readonly ?Color $color;

    /**
     * The colors of the top, right, bottom and left sides, each one null for the color of the border.
     *
     * @var array{?Color, ?Color, ?Color, ?Color}
     */
    public readonly array $sideColors;

    /**
     * The patterns of the top, right, bottom and left sides, each one null for the pattern of the border.
     *
     * @var array{?BorderPattern, ?BorderPattern, ?BorderPattern, ?BorderPattern}
     */
    public readonly array $sidePatterns;

    /**
     * The shapes of the top-left, top-right, bottom-right and bottom-left corners, each one null for the corner of
     * the patterns.
     *
     * @var array{?CornerShape, ?CornerShape, ?CornerShape, ?CornerShape}
     */
    public readonly array $cornerShapes;

    /**
     * @param array<int, Color|string|int|null>|null     $sideColors   The colors of the top, right, bottom and left sides, over the color of the border
     * @param array<int, BorderPattern|string|null>|null $sidePatterns The patterns of the top, right, bottom and left sides, over the pattern of the border
     * @param array<int, CornerShape|null>|null          $cornerShapes The shapes of the top-left, top-right, bottom-right and bottom-left corners
     *
     * @throws InvalidArgumentException When a side or a corner is not one of 0 to 3, or a shape not a CornerShape
     */
    public function __construct(
        int $top,
        int $right,
        int $bottom,
        int $left,
        BorderPattern|string|null $pattern = null,
        Color|string|int|null $color = null,
        ?array $sideColors = null,
        ?array $sidePatterns = null,
        ?array $cornerShapes = null,
    ) {
        $this->top = max(0, $top);
        $this->right = max(0, $right);
        $this->bottom = max(0, $bottom);
        $this->left = max(0, $left);
        $this->pattern = self::normalizePattern($pattern);
        $this->color = null !== $color ? Color::from($color) : null;
        $this->sideColors = self::bySide($sideColors, 'side', static fn (Color|string|int $color): Color => Color::from($color));
        $this->sidePatterns = self::bySide($sidePatterns, 'side', self::normalizePattern(...));
        $this->cornerShapes = self::bySide($cornerShapes, 'corner', static fn (mixed $shape): CornerShape => $shape instanceof CornerShape ? $shape : throw new InvalidArgumentException(\sprintf('The shape of a corner of a border must be a "%s", "%s" given.', CornerShape::class, get_debug_type($shape))));
    }

    /**
     * Create a Border from various input formats.
     *
     * @param self|array<int> $border Border specification:
     *                                - Border instance: returned as-is
     *                                - array with 1 element: all sides
     *                                - array with 2 elements: [top/bottom, left/right]
     *                                - array with 3 elements: [top, left/right, bottom]
     *                                - array with 4 elements: [top, right, bottom, left]
     */
    public static function from(self|array $border, BorderPattern|string|null $pattern = null, Color|string|int|null $color = null): self
    {
        if ($border instanceof self) {
            if (null === $pattern && null === $color) {
                return $border;
            }

            // Its corners kept, and the patterns or the colors of its sides that are not set for all of them
            return new self($border->top, $border->right, $border->bottom, $border->left, $pattern ?? $border->pattern, $color ?? $border->color, null !== $color ? null : $border->sideColors, null !== $pattern ? null : $border->sidePatterns, $border->cornerShapes);
        }

        return match (\count($border)) {
            1 => new self($border[0], $border[0], $border[0], $border[0], $pattern, $color),
            2 => new self($border[0], $border[1], $border[0], $border[1], $pattern, $color),
            3 => new self($border[0], $border[1], $border[2], $border[1], $pattern, $color),
            4 => new self($border[0], $border[1], $border[2], $border[3], $pattern, $color),
            default => throw new InvalidArgumentException('Border array must have 1, 2, 3, or 4 elements.'),
        };
    }

    /**
     * Create a border with all sides equal.
     */
    public static function all(int $value, BorderPattern|string|null $pattern = null, Color|string|int|null $color = null): self
    {
        return new self($value, $value, $value, $value, $pattern, $color);
    }

    /**
     * Create a border with horizontal and vertical values.
     *
     * @param int $x Left/right border
     * @param int $y Top/bottom border
     */
    public static function xy(int $x, int $y = 0, BorderPattern|string|null $pattern = null, Color|string|int|null $color = null): self
    {
        return new self($y, $x, $y, $x, $pattern, $color);
    }

    /**
     * Get horizontal border (left + right).
     */
    public function getHorizontal(): int
    {
        return $this->left + $this->right;
    }

    /**
     * Get vertical border (top + bottom).
     */
    public function getVertical(): int
    {
        return $this->top + $this->bottom;
    }

    /**
     * Create a new border with a different pattern.
     */
    public function withPattern(BorderPattern|string|null $pattern): self
    {
        return new self($this->top, $this->right, $this->bottom, $this->left, $pattern, $this->color, $this->sideColors, null, $this->cornerShapes);
    }

    /**
     * Create a new border with a different color.
     */
    public function withColor(Color|string|int|null $color): self
    {
        return new self($this->top, $this->right, $this->bottom, $this->left, $this->pattern, $color, null, $this->sidePatterns, $this->cornerShapes);
    }

    /**
     * The values of the sides or corners given, from 0 to 3, each one normalized, null where none is given.
     *
     * @template T
     *
     * @param array<array-key, mixed>|null $values
     * @param \Closure(mixed): T           $normalize
     *
     * @return array{?T, ?T, ?T, ?T}
     */
    private static function bySide(?array $values, string $what, \Closure $normalize): array
    {
        $sides = [null, null, null, null];
        foreach ($values ?? [] as $side => $value) {
            if (!\is_int($side) || $side < 0 || $side > 3) {
                throw new InvalidArgumentException(\sprintf('The "%s" values of a border must be keyed from 0 to 3, "%s" given.', $what, $side));
            }
            $sides[$side] = null !== $value ? $normalize($value) : null;
        }

        return $sides;
    }

    /**
     * The pattern of a side: 0 is the top, then clockwise.
     */
    private function getSidePattern(int $side): BorderPattern
    {
        return $this->sidePatterns[$side] ?? $this->pattern;
    }

    /**
     * Create a new border with other widths, the same patterns and colors.
     */
    public function withWidths(int $top, int $right, int $bottom, int $left): self
    {
        return new self($top, $right, $bottom, $left, $this->pattern, $this->color, $this->sideColors, $this->sidePatterns, $this->cornerShapes);
    }

    /**
     * Draws the border around the lines of a box.
     *
     * The inner style is that of the box: its color is that of the border when the border has none, and its
     * background that of the half cells of the patterns drawn toward the inside. The outer style gives the colors
     * of the half cells drawn toward the outside.
     *
     * @param string[] $innerLines The lines inside the border, each one $innerWidth columns wide
     *
     * @return string[] The lines of the box, from the top row of the border to its bottom one
     */
    public function wrapLines(array $innerLines, int $innerWidth, Style $innerStyle, ?Style $outerStyle = null): array
    {
        if ([null, null, null, null] !== $this->sidePatterns || [null, null, null, null] !== $this->sideColors || [null, null, null, null] !== $this->cornerShapes) {
            return $this->wrapLinesBySide($innerLines, $innerWidth, $innerStyle, $outerStyle ?? new Style());
        }

        $pattern = $this->pattern;
        $chars = $pattern->getChars();
        $strategies = $pattern->getStrategies();

        $outerStyle ??= new Style();
        $borderColor = $this->color ?? $innerStyle->getColor();

        $lines = [];

        if ($this->top > 0) {
            for ($row = 0; $row < $this->top; ++$row) {
                $lines[] = $this->buildBorderRow($pattern, $chars[0], $strategies[0], $innerWidth, $this->left, $this->right, $outerStyle, $innerStyle, $borderColor);
            }
        }

        $leftSegment = $this->left > 0 ? $pattern->applyBorderSegment(str_repeat('' !== $chars[1][0] ? $chars[1][0] : ' ', $this->left), $strategies[1][0], $outerStyle, $innerStyle, $borderColor) : '';
        $rightSegment = $this->right > 0 ? $pattern->applyBorderSegment(str_repeat('' !== $chars[1][2] ? $chars[1][2] : ' ', $this->right), $strategies[1][2], $outerStyle, $innerStyle, $borderColor) : '';

        foreach ($innerLines as $line) {
            $lines[] = $leftSegment.$line.$rightSegment;
        }

        if ($this->bottom > 0) {
            for ($row = 0; $row < $this->bottom; ++$row) {
                $lines[] = $this->buildBorderRow($pattern, $chars[2], $strategies[2], $innerWidth, $this->left, $this->right, $outerStyle, $innerStyle, $borderColor);
            }
        }

        return $lines;
    }

    /**
     * Draws a border whose sides have their own patterns or colors, the corners joining them.
     *
     * @param string[] $innerLines
     *
     * @return string[]
     */
    private function wrapLinesBySide(array $innerLines, int $innerWidth, Style $innerStyle, Style $outerStyle): array
    {
        [$top, $right, $bottom, $left] = \array_map($this->getSidePattern(...), [0, 1, 2, 3]);
        $borderColor = $this->color ?? $innerStyle->getColor();
        [$topColor, $rightColor, $bottomColor, $leftColor] = [$this->sideColors[0] ?? $borderColor, $this->sideColors[1] ?? $borderColor, $this->sideColors[2] ?? $borderColor, $this->sideColors[3] ?? $borderColor];
        // A segment of a pattern, at a row and column of its 3x3 grid
        $segment = static function (BorderPattern $pattern, int $row, int $column, int $width, ?Color $color, ?string $char = null) use ($outerStyle, $innerStyle): string {
            $char ??= $pattern->getChars()[$row][$column];

            return $width > 0 ? $pattern->applyBorderSegment(str_repeat('' !== $char ? $char : ' ', $width), $pattern->getStrategies()[$row][$column], $outerStyle, $innerStyle, $color) : '';
        };
        $row = fn (BorderPattern $pattern, int $row, ?Color $color): string => $segment($pattern, $row, 0, $this->left, $color, $this->cornerChar(0 === $row ? 0 : 3, BorderPattern::corner($pattern, $left, 0 === $row ? 0 : 2, 0)))
            .$segment($pattern, $row, 1, $innerWidth, $color)
            .$segment($pattern, $row, 2, $this->right, $color, $this->cornerChar(0 === $row ? 1 : 2, BorderPattern::corner($pattern, $right, 0 === $row ? 0 : 2, 2)));

        $lines = [];
        for ($i = 0; $i < $this->top; ++$i) {
            $lines[] = $row($top, 0, $topColor);
        }
        $leftSegment = $segment($left, 1, 0, $this->left, $leftColor);
        $rightSegment = $segment($right, 1, 2, $this->right, $rightColor);
        foreach ($innerLines as $line) {
            $lines[] = $leftSegment.$line.$rightSegment;
        }
        for ($i = 0; $i < $this->bottom; ++$i) {
            $lines[] = $row($bottom, 2, $bottomColor);
        }

        return $lines;
    }

    /**
     * The character of a corner, from the one the patterns draw there: rounded when it is a light corner, beveled
     * when it is a line.
     *
     * @param int $corner 0 is the top-left one, then clockwise
     */
    private function cornerChar(int $corner, string $char): string
    {
        return match ($this->cornerShapes[$corner]) {
            CornerShape::Round => ['┌' => '╭', '┐' => '╮', '┘' => '╯', '└' => '╰'][$char] ?? $char,
            CornerShape::Bevel => '' === trim($char) ? $char : (0 === $corner % 2 ? '╱' : '╲'),
            default => $char,
        };
    }

    /**
     * @param array<int, string> $chars
     * @param array<int, int>    $strategies
     */
    private function buildBorderRow(BorderPattern $pattern, array $chars, array $strategies, int $innerWidth, int $leftWidth, int $rightWidth, Style $outerStyle, Style $innerStyle, ?Color $borderColor): string
    {
        $left = $leftWidth > 0
            ? $pattern->applyBorderSegment(str_repeat('' !== $chars[0] ? $chars[0] : ' ', $leftWidth), $strategies[0], $outerStyle, $innerStyle, $borderColor)
            : '';
        $middle = $pattern->applyBorderSegment(str_repeat('' !== $chars[1] ? $chars[1] : ' ', $innerWidth), $strategies[1], $outerStyle, $innerStyle, $borderColor);
        $right = $rightWidth > 0
            ? $pattern->applyBorderSegment(str_repeat('' !== $chars[2] ? $chars[2] : ' ', $rightWidth), $strategies[2], $outerStyle, $innerStyle, $borderColor)
            : '';

        return $left.$middle.$right;
    }

    private static function normalizePattern(BorderPattern|string|null $pattern): BorderPattern
    {
        if ($pattern instanceof BorderPattern) {
            return $pattern;
        }

        return BorderPattern::fromName($pattern ?? self::DEFAULT_PATTERN);
    }
}
