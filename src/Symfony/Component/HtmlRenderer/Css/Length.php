<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Css;

/**
 * Evaluates CSS math while the rendering context resolves primitive units.
 *
 * @internal
 */
final class Length
{
    /** The widths of the line width keywords of borders, outlines and column rules */
    public const LINE_WIDTHS = ['thin' => '1px', 'medium' => '3px', 'thick' => '5px'];
    public const MATH_FUNCTIONS = ['calc', 'min', 'max', 'clamp', 'round', 'mod', 'rem', 'abs', 'sign', 'pow', 'sqrt', 'hypot', 'exp', 'log', 'sin', 'cos', 'tan', 'asin', 'acos', 'atan', 'atan2'];

    public static function absolute(float $number, string $unit): ?float
    {
        return match ($unit) {
            'px' => $number,
            'pt' => $number * 4 / 3,
            'pc' => $number * 16,
            'in' => $number * 96,
            'cm' => $number * 96 / 2.54,
            'mm' => $number * 96 / 25.4,
            'q' => $number * 96 / 101.6,
            default => null,
        };
    }

    /**
     * A number, or math resolving to one.
     */
    public static function number(string $value, ?string $angles = null, ?string $expectedDimension = null): ?float
    {
        return self::evaluate($value, static fn (string $token): ?float => is_numeric($token) ? (float) $token : null, $angles, $expectedDimension);
    }

    /**
     * A number, or math resolving to one, with NaN as 0 and the infinities clamped.
     */
    public static function clampedNumber(string $value, ?string $angles = null): ?float
    {
        $number = self::number($value, $angles);

        return null === $number ? null : (is_nan($number) ? 0.0 : max(-1000000000.0, min(1000000000.0, $number)));
    }

    /**
     * Resolves the font and viewport relative units that need no text measurement.
     */
    public static function relative(float $number, string $unit, float $fontSize, float $rootFontSize, float $viewportWidth, float $viewportHeight): ?float
    {
        $factor = match ($unit) {
            'em' => $fontSize,
            'rem' => $rootFontSize,
            // The fallback of CSS Values for a font without an x-height: layout and media lengths use the measured one
            'ex' => $fontSize / 2,
            'rex' => $rootFontSize / 2,
            // Like Chrome, the advance of 水 in the first font, which is 1em in fonts that have it and in those that do not
            'ic' => $fontSize,
            'ric' => $rootFontSize,
            'vw', 'svw', 'lvw', 'dvw', 'vi', 'svi', 'lvi', 'dvi' => $viewportWidth / 100,
            'vh', 'svh', 'lvh', 'dvh', 'vb', 'svb', 'lvb', 'dvb' => $viewportHeight / 100,
            'vmin', 'svmin', 'lvmin', 'dvmin' => min($viewportWidth, $viewportHeight) / 100,
            'vmax', 'svmax', 'lvmax', 'dvmax' => max($viewportWidth, $viewportHeight) / 100,
            default => null,
        };

        return null !== $factor ? $number * $factor : null;
    }

    private int $depth = 0;
    /** @var array{angle?: int, length?: int} */
    private array $dimension = [];

    private function __construct(private readonly \Closure $resolver, private ?string $angles, private readonly bool $typed = false)
    {
    }

    /**
     * The primitive resolver admits numbers and supported length units; angles use the existing angle grammar.
     * An expected length retains dimensions through this same parser instead of treating every math result as a length.
     *
     * @param 'length'|'number'|'angle'|null $expectedDimension
     */
    public static function evaluate(string $value, \Closure $resolver, ?string $angles = null, ?string $expectedDimension = null): ?float
    {
        if (\strlen($value) > 65536) {
            return null;
        }
        $evaluator = new self($resolver, $angles, null !== $expectedDimension);
        $value = trim($value);
        if (!self::isMath($value)) {
            $result = $evaluator->resolve($value);

            return null === $expectedDimension || $evaluator->dimension === ('number' === $expectedDimension ? [] : [$expectedDimension => 1]) || is_numeric($value) && 0.0 === (float) $value ? $result : null;
        }
        $tokens = $evaluator->tokenize($value);
        if (null === $tokens || \count($tokens) > 2048) {
            return null;
        }
        foreach ($tokens as $token) {
            if (str_ends_with($token, '(') && ++$evaluator->depth > 64) {
                return null;
            }
            if (')' === $token) {
                --$evaluator->depth;
            }
        }
        $position = 0;
        $result = $evaluator->parseSum($tokens, $position);

        return $position === \count($tokens) && (null === $expectedDimension || $evaluator->dimension === ('number' === $expectedDimension ? [] : [$expectedDimension => 1])) ? $result : null;
    }

    public static function linear(\Closure $at): ?array
    {
        $zero = $at(0.0);
        $hundred = $at(100.0);
        if (null === $zero || null === $hundred || !is_finite($zero) || !is_finite($hundred)) {
            return null;
        }
        foreach ([7.0, 33.0, 1000.0] as $room) {
            $size = $at($room);
            if (null === $size || !is_finite($size) || abs($size - $zero - $room / 100 * ($hundred - $zero)) > 0.001) {
                return null;
            }
        }

        return [max(-1000.0, min(1000.0, $hundred - $zero)), max(-10000.0, min(10000.0, $zero))];
    }

    public static function isMath(string $value): bool
    {
        return false !== ($open = strpos($value, '(')) && \in_array(strtolower(substr($value, 0, $open)), self::MATH_FUNCTIONS, true);
    }

    private function resolve(string $value): ?float
    {
        if (preg_match('/^(-?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)(deg|grad|rad|turn)$/i', $value, $m)) {
            if (null === $this->angles && !$this->typed) {
                return null;
            }
            if ($this->typed) {
                $this->dimension = ['angle' => 1];
            }
            $degrees = (float) $m[1] * match (strtolower($m[2])) {
                'grad' => 0.9,
                'rad' => 180 / \M_PI,
                'turn' => 360,
                default => 1,
            };

            return 'rad' === $this->angles ? deg2rad($degrees) : $degrees;
        }

        $result = ($this->resolver)($value);
        if ($this->typed && null !== $result) {
            $this->dimension = is_numeric($value) ? [] : ['length' => 1];
        }

        return $result;
    }

    /**
     * @return list<string>|null
     */
    private function tokenize(string $value): ?array
    {
        if (!preg_match_all('/\s*((?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?[a-z%]*|[a-z][a-z0-9-]*\(|[a-z][a-z-]*|[()+*\/,-])/iA', $value, $m) || implode('', $m[0]) !== rtrim($value)) {
            return null;
        }

        return \array_map('strtolower', $m[1]);
    }

    /**
     * @param list<string> $tokens
     */
    private function parseSum(array $tokens, int &$position): ?float
    {
        $result = $this->parseProduct($tokens, $position);
        while (null !== $result && \in_array($tokens[$position] ?? null, ['+', '-'], true)) {
            $operator = $tokens[$position++];
            $dimension = $this->dimension;
            $operand = $this->parseProduct($tokens, $position);
            if (null === $operand || $this->typed && $dimension !== $this->dimension) {
                return null;
            }
            $result = '+' === $operator ? $result + $operand : $result - $operand;
        }

        return $result;
    }

    /**
     * @param list<string> $tokens
     */
    private function parseProduct(array $tokens, int &$position): ?float
    {
        $result = $this->parseFactor($tokens, $position);
        while (null !== $result && \in_array($tokens[$position] ?? null, ['*', '/'], true)) {
            $operator = $tokens[$position++];
            $dimension = $this->dimension;
            $operand = $this->parseFactor($tokens, $position);
            if (null === $operand || '/' === $operator && 0.0 === $operand) {
                return null;
            }
            if ($this->typed) {
                $this->dimension = self::combineDimensions($dimension, $this->dimension, '*' === $operator ? 1 : -1);
            }
            $result = '*' === $operator ? $result * $operand : $result / $operand;
        }

        return $result;
    }

    /**
     * @param list<string> $tokens
     */
    private function parseFactor(array $tokens, int &$position): ?float
    {
        $token = $tokens[$position++] ?? null;
        if ('-' === $token) {
            $factor = $this->parseFactor($tokens, $position);

            return null === $factor ? null : -$factor;
        }
        if ('(' === $token || 'calc(' === $token) {
            $result = $this->parseSum($tokens, $position);

            return ')' === ($tokens[$position++] ?? null) ? $result : null;
        }
        // The constants of CSS Values
        $constant = match ($token) {
            'e' => \M_E,
            'pi' => \M_PI,
            'infinity' => \INF,
            'nan' => \NAN,
            default => null,
        };
        if (null !== $constant) {
            if ($this->typed) {
                $this->dimension = [];
            }

            return $constant;
        }
        if (null !== $token && str_ends_with($token, '(') && \in_array($function = substr($token, 0, -1), self::MATH_FUNCTIONS, true)) {
            return $this->parseFunction($function, $tokens, $position);
        }

        return null === $token || str_ends_with($token, '(') ? null : $this->resolve($token);
    }

    /**
     * Evaluates a math function from its comma-separated arguments.
     *
     * @param list<string> $tokens
     */
    private function parseFunction(string $function, array $tokens, int &$position): ?float
    {
        // round() starts with its rounding strategy
        $strategy = 'nearest';
        if ('round' === $function && \in_array($tokens[$position] ?? null, ['nearest', 'up', 'down', 'to-zero'], true)) {
            $strategy = $tokens[$position++];
            if (',' !== ($tokens[$position++] ?? null)) {
                return null;
            }
        }
        $angles = $this->angles;
        // Angles in radians for a trigonometric function, through the functions nested in it too
        if (\in_array($function, ['sin', 'cos', 'tan'], true)) {
            $this->angles = 'rad';
        }
        try {
            $arguments = [];
            $dimensions = [];
            do {
                $argument = $this->parseSum($tokens, $position);
                if (null === $argument) {
                    return null;
                }
                $arguments[] = $argument;
                if ($this->typed) {
                    $dimensions[] = $this->dimension;
                }
            } while (',' === ($tokens[$position] ?? null) && ++$position);
        } finally {
            $this->angles = $angles;
        }
        if (')' !== ($tokens[$position++] ?? null)) {
            return null;
        }
        if ($this->typed) {
            $dimension = self::functionDimension($function, $dimensions);
            if (null === $dimension) {
                return null;
            }
            $this->dimension = $dimension;
        }
        $count = \count($arguments);
        [$a, $b] = $arguments + [1 => null];

        $result = match ($function) {
            'calc' => 1 === $count ? $a : null,
            'min' => min($arguments),
            'max' => max($arguments),
            'clamp' => 3 === $count ? max($arguments[0], min($arguments[1], $arguments[2])) : null,
            // Rounded to a multiple of the step, 1 by default.
            'round' => $count <= 2 ? $this->round($strategy, $a, $b ?? 1.0) : null,
            'mod' => 2 === $count ? 0.0 === $b ? \NAN : $a - $b * floor($a / $b) : null,
            'rem' => 2 === $count ? 0.0 === $b ? \NAN : fmod($a, $b) : null,
            'abs' => 1 === $count ? abs($a) : null,
            'sign' => 1 === $count ? ($a <=> 0.0) * 1.0 : null,
            'pow' => 2 === $count ? $a ** $b : null,
            'sqrt' => 1 === $count ? $a < 0 ? \NAN : sqrt($a) : null,
            'hypot' => sqrt(array_sum(\array_map(static fn (float $x): float => $x * $x, $arguments))),
            'exp' => 1 === $count ? exp($a) : null,
            'log' => $count <= 2 ? $a <= 0 ? $a < 0 ? \NAN : -\INF : (null === $b ? log($a) : log($a, $b)) : null,
            'sin' => 1 === $count ? sin($a) : null,
            'cos' => 1 === $count ? cos($a) : null,
            'tan' => 1 === $count ? tan($a) : null,
            // Angles, in degrees
            'asin' => 1 === $count ? rad2deg(asin($a)) : null,
            'acos' => 1 === $count ? rad2deg(acos($a)) : null,
            'atan' => 1 === $count ? rad2deg(atan($a)) : null,
            'atan2' => 2 === $count ? rad2deg(atan2($a, $b)) : null,
            default => null,
        };

        return $this->typed && \in_array($function, ['asin', 'acos', 'atan', 'atan2'], true) && 'rad' === $this->angles && null !== $result ? deg2rad($result) : $result;
    }

    /**
     * @param array{angle?: int, length?: int} $left
     * @param array{angle?: int, length?: int} $right
     *
     * @return array{angle?: int, length?: int}
     */
    private static function combineDimensions(array $left, array $right, int $sign): array
    {
        foreach ($right as $unit => $power) {
            $left[$unit] = ($left[$unit] ?? 0) + $sign * $power;
            if (0 === $left[$unit]) {
                unset($left[$unit]);
            }
        }
        ksort($left);

        return $left;
    }

    /**
     * @param list<array{angle?: int, length?: int}> $arguments
     *
     * @return array{angle?: int, length?: int}|null
     */
    private static function functionDimension(string $function, array $arguments): ?array
    {
        if (!$arguments) {
            return null;
        }
        $first = $arguments[0];
        $same = array_all($arguments, static fn (array $argument): bool => $argument === $first);

        return match ($function) {
            'calc', 'min', 'max', 'clamp', 'hypot', 'abs', 'mod', 'rem' => $same ? $first : null,
            'round' => $same && (\count($arguments) > 1 || [] === $first) ? $first : null,
            'sign' => [],
            'pow', 'sqrt', 'exp', 'log' => $same && [] === $first ? [] : null,
            'sin', 'cos', 'tan' => [] === $first || ['angle' => 1] === $first ? [] : null,
            'asin', 'acos', 'atan' => [] === $first ? ['angle' => 1] : null,
            'atan2' => $same ? ['angle' => 1] : null,
            default => null,
        };
    }

    /**
     * Rounds to a multiple of the step, like round() of CSS Values.
     */
    private function round(string $strategy, float $value, float $step): float
    {
        if (0.0 === $step) {
            return \NAN;
        }
        $step = abs($step);
        if (!is_finite($value)) {
            return $value;
        }
        if (!is_finite($step)) {
            // Infinitely large steps: 0, or the infinity the strategy goes to
            return match ($strategy) {
                'up' => $value > 0 ? \INF : 0.0,
                'down' => $value < 0 ? -\INF : 0.0,
                default => 0.0,
            };
        }
        $multiple = $value / $step;

        return $step * match ($strategy) {
            'up' => ceil($multiple),
            'down' => floor($multiple),
            'to-zero' => $multiple < 0 ? ceil($multiple) : floor($multiple),
            // Half way rounds up, towards positive infinity
            default => floor($multiple + 0.5),
        };
    }
}
