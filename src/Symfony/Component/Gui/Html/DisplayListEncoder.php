<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Html;

use Symfony\Component\HtmlRenderer\Css\ColorSpace;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\GradientGeometry;

/**
 * Turns a display list into the drawing operations of the host protocol.
 *
 * The hosts draw a few shapes, text and images: what CSS means (colors, the
 * styles of borders and underlines, backgrounds that repeat, gradients) is
 * resolved here, once for all of them. What is out of the surface is left out.
 *
 * Filters, masks, blend modes, image borders and blurred text shadows are not
 * drawn: what they apply to is, without them.
 *
 * @internal
 */
final class DisplayListEncoder
{
    /** The most tiles of a gradient drawn one by one */
    private const MAX_GRADIENT_TILES = 2048;
    /** The most stops of a gradient, repeated ones too: its last color goes on after them */
    private const MAX_STOPS = 8192;
    /** The most bytes of the operations, about: their message must fit in a frame. What comes after is not drawn */
    private const MAX_BYTES = 6 * 1024 * 1024;
    /** A box larger than this has the shadow of its part on screen only */
    private const MAX_SHADOW_SIZE = 4096.0;
    /** The widest blur of a shadow: browsers do not blur more either */
    private const MAX_BLUR = 1000.0;
    /** The most tiles drawn one by one: those that touch are a pattern, with no limit */
    private const MAX_TILES = 65536;
    /** The most bytes of an image: its message must fit in a frame, encoded */
    private const MAX_IMAGE_BYTES = 12 * 1024 * 1024 - 4096;
    /** The segments of a quarter of an ellipse */
    private const CORNER_SEGMENTS = 8;

    /** @var list<array<string, mixed>> */
    private array $ops = [];
    /** The size of the operations, about */
    private int $bytes = 0;
    private bool $full = false;
    /** @var list<array{string, bool}> What each push is, and whether the host got it */
    private array $stack = [];
    /** @var list<array{array{float, float, float, float, float, float}, array{float, float, float, float}}> The matrix and the visible box around each push */
    private array $saved = [];
    /** @var array{float, float, float, float, float, float} */
    private array $matrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
    /** @var array{float, float, float, float} The visible box, on the surface: left, top, right, bottom */
    private array $visible = [0.0, 0.0, 0.0, 0.0];
    /** @var array<string, array{string, string}> */
    private array $images = [];
    /** @var array<string, array{float, float, float, float}> */
    private array $colors = [];
    private string $scheme = 'light';
    /** The operations whose boxes go to whole pixels, like in browsers, for sharp edges */
    private const SNAPPED = ['rectangle' => true, 'border' => true, 'box-shadow' => true, 'gradient' => true, 'background-image' => true, 'push-clip' => true];

    /**
     * @param float                                                                      $scale       The pixels of the screen in a pixel of the document
     * @param bool                                                                       $svg         Whether the host draws SVG images
     * @param (\Closure(string, string): ?array{array{float, float, float}, float})|null $colorLookup The system colors
     */
    public function __construct(
        private readonly float $scale = 1.0,
        private readonly bool $svg = false,
        private readonly ?\Closure $colorLookup = null,
    ) {
    }

    /**
     * @param 'light'|'dark' $scheme
     *
     * @return list<array<string, mixed>>
     */
    public function encode(DisplayList $list, float $width, float $height, string $scheme = 'light'): array
    {
        $this->ops = $this->stack = $this->saved = $this->images = [];
        $this->bytes = 0;
        $this->full = false;
        $this->matrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $this->visible = [0.0, 0.0, $width, $height];
        if ($scheme !== $this->scheme || \count($this->colors) > 4096) {
            $this->colors = [];
        }
        $this->scheme = $scheme;

        foreach ($list as $operation) {
            $this->operation($operation);
        }
        while ($this->stack) {
            $this->pop();
        }

        return $this->ops;
    }

    /**
     * The images the last operations draw.
     *
     * @return array<string, array{string, string}> The type and the bytes of each, by id
     */
    public function getImages(): array
    {
        return $this->images;
    }

    /**
     * @param array<string, mixed> $o
     */
    private function operation(array $o): void
    {
        $type = $o['type'];
        if (isset(self::SNAPPED[$type])) {
            $o = $this->snap($o);
        }
        if (str_starts_with($type, 'push-')) {
            $this->push(substr($type, 5), $o);

            return;
        }
        if (str_starts_with($type, 'pop-')) {
            $this->pop();

            return;
        }
        if ($this->visible[0] >= $this->visible[2] || $this->visible[1] >= $this->visible[3] || $this->full) {
            return;
        }

        match ($type) {
            'text' => $this->text($o),
            'caret' => $this->caret($o),
            'rectangle' => $this->fill([$o['x'], $o['y'], $o['width'], $o['height']], $this->radii($o), $this->color($o['color'] ?? 'black')),
            'border' => $this->border($o),
            'box-shadow' => $this->boxShadow($o),
            'text-shadow' => $this->textShadow($o),
            'gradient' => $this->gradient($o),
            'background-image' => $this->backgroundImage($o),
            'image', 'svg' => $this->image($o),
            'background-group' => array_walk($o['layers'], fn (array $layer) => $this->operation($layer)),
            'line' => $this->line([$o['x1'], $o['y1'], $o['x2'], $o['y2']], $o['width'], $o['style'], $this->color($o['color']), true),
            'scrollbar' => $this->scrollbar($o),
            default => null,
        };
    }

    /**
     * Adds an operation, unless the message would be too large: a document may ask for any number of them, of any size.
     *
     * @param array<string, mixed> $op
     *
     * @return bool Whether it was added: once one is not, none is
     */
    private function add(array $op): bool
    {
        $size = self::size($op);
        if ($this->full || $this->bytes + $size > self::MAX_BYTES) {
            $this->full = true;

            return false;
        }
        $this->bytes += $size;
        $this->ops[] = $op;

        return true;
    }

    /**
     * The most bytes of an operation, about; that of a push counts its pop.
     *
     * @param array<string, mixed> $op
     */
    private static function size(array $op): int
    {
        return 250 + 10 * \count($op['points'] ?? []) + 40 * \count($op['stops'] ?? []) + 3 * \strlen($op['text'] ?? '') + 3 * \strlen(implode('', $op['font']['family'] ?? []));
    }

    /**
     * The part of the surface that is seen, where the next operation is drawn.
     *
     * @return array{float, float, float, float}|null Left, top, right, bottom; null when the matrix flattens it
     */
    private function visibleHere(): ?array
    {
        [$a, $b, $c, $d, $e, $f] = $this->matrix;
        $determinant = $a * $d - $b * $c;
        if (abs($determinant) < 1e-9) {
            return null;
        }
        $xs = $ys = [];
        foreach ([0, 2] as $left) {
            foreach ([1, 3] as $top) {
                $x = $this->visible[$left] - $e;
                $y = $this->visible[$top] - $f;
                $xs[] = ($d * $x - $c * $y) / $determinant;
                $ys[] = ($a * $y - $b * $x) / $determinant;
            }
        }

        return [min($xs), min($ys), max($xs), max($ys)];
    }

    /**
     * A box with nothing far out of sight, cut in steps: scrolling does not make another shadow each time.
     *
     * @param array{float, float, float, float} $box
     *
     * @return array{float, float, float, float}
     */
    private function near(array $box, float $margin): array
    {
        if ($box[2] <= self::MAX_SHADOW_SIZE && $box[3] <= self::MAX_SHADOW_SIZE || null === $visible = $this->visibleHere()) {
            return $box;
        }
        foreach ([0, 1] as $axis) {
            $before = floor(max(0.0, $visible[$axis] - $margin - $box[$axis]) / 1024) * 1024;
            $after = floor(max(0.0, $box[$axis] + $box[$axis + 2] - $visible[$axis + 2] - $margin) / 1024) * 1024;
            $box[$axis] += $before;
            $box[$axis + 2] = max(0.0, $box[$axis + 2] - $before - $after);
        }

        return $box;
    }

    /**
     * @param array<string, mixed> $o
     *
     * @return array<string, mixed>
     */
    private function snap(array $o): array
    {
        foreach ([['x', 'width'], ['y', 'height']] as $axis => [$start, $size]) {
            $from = $this->pixel((float) $o[$start], $axis);
            $to = $this->pixel($o[$start] + $o[$size], $axis);
            // What is thinner than a pixel stays one
            $o[$size] = $o[$size] > 0 && $to <= $from && 'rectangle' === $o['type'] ? 1 / $this->scale : $to - $from;
            $o[$start] = $from;
        }

        return $o;
    }

    /**
     * The closest pixel of the screen to a position, when the axes of the document are those of the screen.
     *
     * @param int $axis 0: x, 1: y
     */
    private function pixel(float $position, int $axis): float
    {
        [$a, $b, $c, $d] = $this->matrix;
        if (1.0 !== $a || 0.0 !== $b || 0.0 !== $c || 1.0 !== $d) {
            return $position;
        }

        return round(($position + $this->matrix[4 + $axis]) * $this->scale) / $this->scale - $this->matrix[4 + $axis];
    }

    /**
     * @param array<string, mixed> $o
     */
    private function push(string $type, array $o): void
    {
        $this->saved[] = [$this->matrix, $this->visible];
        $op = null;
        if ('clip' === $type) {
            // An axis that is not clipped goes past the surface, whatever the matrix
            $x = ($o['clip-x'] ?? true) ? [(float) $o['x'], (float) $o['width']] : [-1e5, 2e5];
            $y = ($o['clip-y'] ?? true) ? [(float) $o['y'], (float) $o['height']] : [-1e5, 2e5];
            $box = [$x[0], $y[0], max(0.0, $x[1]), max(0.0, $y[1])];
            $bounds = $this->bounds($box);
            $this->visible = [max($this->visible[0], $bounds[0]), max($this->visible[1], $bounds[1]), min($this->visible[2], $bounds[2]), min($this->visible[3], $bounds[3])];
            $op = ['o' => 'clip', 'rect' => self::numbers($box)] + self::corners('radii', $box, $this->radii($o));
        } elseif ('transform' === $type) {
            $this->matrix = self::multiply($this->matrix, \array_map(\floatval(...), $o['matrix']));
            $op = ['o' => 'transform', 'matrix' => \array_map(static fn (float $value): int|float => self::number($value, 6), \array_map(\floatval(...), $o['matrix']))];
        } elseif ('opacity' === $type) {
            if ($o['opacity'] <= SurfaceControls::HIDDEN_OPACITY) {
                $this->visible = [0.0, 0.0, 0.0, 0.0];
            } else {
                $op = ['o' => 'opacity', 'opacity' => self::number((float) $o['opacity'], 3)];
            }
        }
        $this->stack[] = [$type, null !== $op && $this->add($op)];
    }

    private function pop(): void
    {
        if (!$this->stack) {
            return;
        }
        [, $sent] = array_pop($this->stack);
        [$this->matrix, $this->visible] = array_pop($this->saved);
        if (!$sent) {
            return;
        }
        $last = \count($this->ops) - 1;
        $clip = $this->ops[$last - 1] ?? null;
        if (\in_array($this->ops[$last]['o'], ['clip', 'transform', 'opacity'], true)) {
            // Nothing was drawn since the push: neither is sent
            $this->bytes -= self::size(array_pop($this->ops));
        } elseif ('clip' === ($clip['o'] ?? null) && 'fill' === $this->ops[$last]['o'] && $clip['rect'] === $this->ops[$last]['rect'] && !isset($this->ops[$last]['radii'])) {
            // A color cut to a rounded box is a rounded box of that color
            array_splice($this->ops, $last - 1, 2, [array_replace($clip, $this->ops[$last])]);
        } else {
            // Always: its push went
            $this->ops[] = ['o' => 'pop'];
        }
    }

    /**
     * @param array<string, mixed> $o
     */
    private function text(array $o): void
    {
        $text = strtr($o['text'], ["\t" => ' ', "\n" => ' ', "\r" => ' ', "\0" => '']);
        $size = (float) $o['font-size'];
        $baseline = $this->pixel((float) ($o['baseline'] ?? $o['y'] + $o['height'] * 0.8), 1);
        // Glyphs may go out of their line box
        if ($size <= 0 || !$this->isVisible([$o['x'] - $size, min($o['y'], $baseline - 1.5 * $size), $o['width'] + 2 * $size, max($o['height'], 3 * $size)])) {
            return;
        }

        $lines = array_diff(preg_split('/\s+/', strtolower($o['text-decoration-line'] ?? 'none'), -1, \PREG_SPLIT_NO_EMPTY), ['none']);
        $decoration = $lines ? $this->color($o['text-decoration-color'] ?? $o['color']) : [0.0, 0.0, 0.0, 0.0];
        $thickness = max(1.0, is_numeric($o['text-decoration-thickness'] ?? null) ? (float) $o['text-decoration-thickness'] : round($size / 16));
        foreach (['underline' => $baseline + $thickness / 2 + max(1.0, $size * 0.06), 'overline' => $baseline - $size * 0.9] as $line => $y) {
            if (\in_array($line, $lines, true)) {
                $this->line([$o['x'], $y, $o['x'] + $o['width'], $y], $thickness, $o['text-decoration-style'] ?? 'solid', $decoration);
            }
        }

        $color = $this->color($o['color'] ?? 'black');
        if ($color[3] > 0 && '' !== trim($text, ' ')) {
            $font = new FontStyle($o['font-family'] ?? 'sans-serif', $size, 0.0, $o['font-weight'] ?? 400, style: $o['font-style'] ?? 'normal', variantCaps: $o['font-variant-caps'] ?? 'normal');
            $this->add(['o' => 'text', 'x' => self::number($o['x']), 'y' => self::number($baseline), 'text' => $text, 'font' => HostTextMeasurer::describe($font), 'color' => self::rgba($color)]
                + ('rtl' === ($o['direction'] ?? 'ltr') ? ['rtl' => true] : [])
                + (0.0 !== (float) ($o['letter-spacing'] ?? 0) ? ['letterSpacing' => self::number($o['letter-spacing'])] : [])
                + (0.0 !== (float) ($o['word-spacing'] ?? 0) ? ['wordSpacing' => self::number($o['word-spacing'])] : []));
        }

        if (\in_array('line-through', $lines, true)) {
            $y = $baseline - $size * 0.28;
            $this->line([$o['x'], $y, $o['x'] + $o['width'], $y], $thickness, $o['text-decoration-style'] ?? 'solid', $decoration);
        }
    }

    /**
     * @param array<string, mixed> $o
     */
    private function caret(array $o): void
    {
        $count = \count($this->ops);
        $this->fill([$o['x'], $o['y'], $o['width'], $o['height']], [], $this->color($o['color'] ?? 'black'));
        if ($count < \count($this->ops)) {
            $this->ops[$count]['caret'] = true;
        }
    }

    /**
     * @param array<string, mixed> $o
     */
    private function textShadow(array $o): void
    {
        foreach (array_reverse($o['layers']) as $layer) {
            if ($this->full) {
                return;
            }
            if ($layer['blur'] > 0) {
                continue;
            }
            $this->text(['x' => $o['source']['x'] + $layer['x'], 'y' => $o['source']['y'] + $layer['y'], 'baseline' => ($o['source']['baseline'] ?? $o['source']['y'] + $o['source']['height'] * 0.8) + $layer['y'], 'color' => $layer['color'], 'text-decoration-color' => $layer['color']] + $o['source']);
        }
    }

    /**
     * @param array<string, mixed> $o
     */
    private function boxShadow(array $o): void
    {
        $radii = $this->radii($o);
        foreach (array_reverse($o['layers']) as $layer) {
            if ($this->full) {
                return;
            }
            $layer['blur'] = min(self::MAX_BLUR, (float) $layer['blur']);
            $color = $this->color($layer['color']);
            $inset = $o['inset'] ?? $layer['inset'] ?? false;
            $hole = [(float) $o['x'], (float) $o['y'], (float) $o['width'], (float) $o['height']];
            $holeRadii = $radii;
            $spread = (float) $layer['spread'];
            if ($inset) {
                $widths = \array_map(\floatval(...), $o['border-widths'] ?? [0, 0, 0, 0]);
                $holeRadii = self::insetRadii($radii, $widths);
                $hole = self::inset($hole, $widths);
                $spread = -$spread;
            }
            $box = [$hole[0] + $layer['x'] - $spread, $hole[1] + $layer['y'] - $spread, max(0.0, $hole[2] + 2 * $spread), max(0.0, $hole[3] + 2 * $spread)];
            $reach = $inset ? 0.0 : 1.5 * $layer['blur'];
            if ($color[3] <= 0 || !$this->isVisible($inset ? $hole : [$box[0] - $reach, $box[1] - $reach, $box[2] + 2 * $reach, $box[3] + 2 * $reach])) {
                continue;
            }
            $boxRadii = \array_map(static fn (array $radius): array => $radius[0] > 0 && $radius[1] > 0 ? [max(0.0, $radius[0] + $spread), max(0.0, $radius[1] + $spread)] : [0.0, 0.0], $holeRadii);
            if (!$inset && $layer['blur'] <= 0 && 0.0 === (float) $layer['x'] && 0.0 === (float) $layer['y'] && $spread > 0) {
                $this->ring($box, $boxRadii, $hole, $holeRadii, $color);
                continue;
            }
            $margin = 2 * $layer['blur'] + 2 + max([0.0, ...array_merge(...$boxRadii, ...$holeRadii)]);
            $box = $this->near($box, $margin);
            $hole = $this->near($hole, $margin);
            $this->add(['o' => 'shadow', 'rect' => self::numbers($box)] + self::corners('radii', $box, $boxRadii)
                + ['hole' => self::numbers($hole)] + self::corners('holeRadii', $hole, $holeRadii)
                + ['blur' => self::number((float) $layer['blur']), 'color' => self::rgba($color)] + ($inset ? ['inset' => true] : []));
        }
    }

    /**
     * @param array<string, mixed> $o
     */
    private function border(array $o): void
    {
        $box = [(float) $o['x'], (float) $o['y'], (float) $o['width'], (float) $o['height']];
        if (!$this->isVisible($box)) {
            return;
        }
        $sides = [];
        foreach (['top', 'right', 'bottom', 'left'] as $name) {
            $side = $o['sides'][$name] ?? $o;
            $style = strtolower($side['style'] ?? 'solid');
            $sides[] = ['width' => \in_array($style, ['none', 'hidden'], true) ? 0.0 : max(0.0, (float) $side['thickness']), 'color' => $this->color($side['color'] ?? 'black'), 'style' => $style];
        }
        $widths = array_column($sides, 'width');
        $radii = $this->radii($o);
        $drawn = array_filter($sides, static fn (array $side): bool => $side['width'] > 0 && $side['color'][3] > 0);
        if (!$drawn) {
            return;
        }

        $first = $drawn[array_key_first($drawn)];
        $plain = array_all($drawn, static fn (array $side): bool => $side['color'] === $first['color'] && $side['style'] === $first['style']) && \count($drawn) === \count(array_filter($widths));
        if ($plain && 'solid' === $first['style']) {
            $this->ring($box, $radii, self::inset($box, $widths), self::insetRadii($radii, $widths), $first['color']);

            return;
        }
        if ($plain && 'double' === $first['style'] && min(array_filter($widths)) >= 3) {
            $third = \array_map(static fn (float $width): float => round($width / 3), $widths);
            $this->ring($box, $radii, self::inset($box, $third), self::insetRadii($radii, $third), $first['color']);
            $two = \array_map(static fn (float $width, float $third): float => $width - $third, $widths, $third);
            $this->ring(self::inset($box, $two), self::insetRadii($radii, $two), self::inset($box, $widths), self::insetRadii($radii, $widths), $first['color']);

            return;
        }

        foreach ($drawn as $index => $side) {
            $this->borderSide($box, $radii, $widths, $index, $side['style'], $side['width'], $side['color']);
        }
    }

    /**
     * One side of a border, from the middle of a corner to the middle of the next one.
     *
     * @param array{float, float, float, float} $box
     * @param list<array{float, float}>         $radii
     * @param list<float>                       $widths
     * @param int                               $index  0: top, 1: right, 2: bottom, 3: left
     * @param array{float, float, float, float} $color
     */
    private function borderSide(array $box, array $radii, array $widths, int $index, string $style, float $width, array $color): void
    {
        $at = fn (float $share): array => $this->sidePoints(self::inset($box, \array_map(static fn (float $width): float => $width * $share, $widths)), self::insetRadii($radii, \array_map(static fn (float $width): float => $width * $share, $widths)), $index);
        $band = function (float $from, float $to, array $color) use ($at): void {
            $this->add(['o' => 'poly', 'points' => self::flatten([...$at($from), ...array_reverse($at($to))]), 'color' => self::rgba($color)]);
        };

        if (('dotted' === $style || 'dashed' === $style) && $width > 0) {
            $this->strokeStyled($at(0.5), $width, $style, $color);

            return;
        }
        $top = 0 === $index || 3 === $index;
        $shade = self::shade($color);
        if ('double' === $style && $width >= 3) {
            $band(0.0, 1 / 3, $color);
            $band(2 / 3, 1.0, $color);
        } elseif ('groove' === $style || 'ridge' === $style) {
            $outer = ('groove' === $style) === $top;
            $band(0.0, 0.5, $outer ? $shade : $color);
            $band(0.5, 1.0, $outer ? $color : $shade);
        } elseif ('inset' === $style || 'outset' === $style) {
            $band(0.0, 1.0, ('inset' === $style) === $top ? $shade : $color);
        } else {
            $band(0.0, 1.0, $color);
        }
    }

    /**
     * The points of a side of a rounded box, from the middle of a corner to the middle of the next one.
     *
     * @param array{float, float, float, float} $box
     * @param list<array{float, float}>         $radii
     *
     * @return list<array{float, float}>
     */
    private function sidePoints(array $box, array $radii, int $index): array
    {
        [$x, $y, $width, $height] = $box;
        $corner = static function (int $corner, float $share) use ($x, $y, $width, $height, $radii): array {
            [$rx, $ry] = $radii[$corner] ?? [0.0, 0.0];
            // The angle of a corner goes a quarter of a turn, clockwise, from the side before it to the one after it
            $angle = \M_PI + ($corner + $share) * \M_PI_2;
            $cx = 0 === $corner || 3 === $corner ? $x + $rx : $x + $width - $rx;
            $cy = $corner < 2 ? $y + $ry : $y + $height - $ry;

            return [$cx + $rx * cos($angle), $cy + $ry * sin($angle)];
        };
        $next = ($index + 1) % 4;
        $points = [];
        foreach ([[$index, 0.5, 1.0], [$next, 0.0, 0.5]] as [$number, $from, $to]) {
            if (($radii[$number][0] ?? 0.0) <= 0 || ($radii[$number][1] ?? 0.0) <= 0) {
                $points[] = $corner($number, $from);
                continue;
            }
            $half = intdiv(self::CORNER_SEGMENTS, 2);
            for ($step = 0; $step <= $half; ++$step) {
                $points[] = $corner($number, $from + ($to - $from) * $step / $half);
            }
        }

        return $points;
    }

    /**
     * A straight line: an underline, or a border that tables share.
     *
     * @param array{float, float, float, float} $ends
     * @param array{float, float, float, float} $color
     * @param bool                              $square Whether it goes on past its ends by half its width, to fill corners
     */
    private function line(array $ends, float $width, string $style, array $color, bool $square = false): void
    {
        [$x1, $y1, $x2, $y2] = \array_map(\floatval(...), $ends);
        if ($color[3] <= 0 || $width <= 0 || \in_array($style, ['none', 'hidden'], true)) {
            return;
        }
        if (!$this->isVisible([min($x1, $x2) - 2 * $width, min($y1, $y2) - 2 * $width, abs($x2 - $x1) + 4 * $width, abs($y2 - $y1) + 4 * $width])) {
            return;
        }
        $horizontal = $y1 === $y2;
        if ('wavy' === $style && $horizontal) {
            $points = [];
            $length = max(4.0, 4 * $width);
            $visible = $this->visibleHere() ?? [$x1, $y1, $x1, $y1];
            // The waves in sight, where they would be from the start of the line
            $start = $x1 + $length * max(0.0, floor(($visible[0] - $x1) / $length));
            $x2 = min($x2, $visible[2] + $length);
            for ($index = 0; $index < 8192 && ($x = $start + $index * $length / 4) < $x2; ++$index) {
                $points[] = [$x, $y1 + $width * sin(($x - $x1) / $length * 2 * \M_PI)];
            }
            if ($index < 8192) {
                $points[] = [$x2, $y1 + $width * sin(($x2 - $x1) / $length * 2 * \M_PI)];
            }
            if (\count($points) > 1) {
                $this->add(['o' => 'stroke', 'points' => self::flatten($points), 'width' => self::number($width), 'color' => self::rgba($color)]);
            }

            return;
        }
        if ('dotted' === $style || 'dashed' === $style) {
            $this->strokeStyled([[$x1, $y1], [$x2, $y2]], $width, $style, $color);

            return;
        }

        $end = $square ? $width / 2 : 0.0;
        $bar = fn (float $shift, float $width) => $this->fill(
            $horizontal ? [$x1 - $end, $y1 + $shift - $width / 2, $x2 - $x1 + 2 * $end, $width] : [$x1 + $shift - $width / 2, $y1 - $end, $width, $y2 - $y1 + 2 * $end],
            [], $color,
        );
        if ('double' === $style && $square && $width >= 3) {
            $bar(-$width / 3, $width / 3);
            $bar($width / 3, $width / 3);
        } elseif ('double' === $style && !$square) {
            $bar(0.0, $width);
            $bar(2 * $width, $width);
        } else {
            $bar(0.0, $width);
        }
    }

    /**
     * @param list<array{float, float}>         $points
     * @param array{float, float, float, float} $color
     */
    private function strokeStyled(array $points, float $width, string $style, array $color): void
    {
        $length = 0.0;
        for ($index = 1; $index < \count($points); ++$index) {
            $length += hypot($points[$index][0] - $points[$index - 1][0], $points[$index][1] - $points[$index - 1][1]);
        }
        if ($length <= 0) {
            return;
        }
        $round = 'dotted' === $style && $width >= 2;
        $on = 'dashed' === $style ? max(3.0, 2 * $width) : ($round ? 0.0 : $width);
        // The gap that makes the last dash end where the line does
        $period = $on + ('dashed' === $style ? max(2.0, $width) : ($round ? 2 * $width : $width));
        $count = max(1.0, round(($length - $on) / $period));
        $this->add(['o' => 'stroke', 'points' => self::flatten($points), 'width' => self::number($width), 'color' => self::rgba($color),
            'dash' => self::numbers([$on, max(0.5, ($length - $on) / $count - $on)])] + ($round ? ['round' => true] : []));
    }

    /**
     * @param array<string, mixed> $o
     */
    private function scrollbar(array $o): void
    {
        $box = static fn (array $rect): array => [(float) $rect['x'], (float) $rect['y'], (float) $rect['width'], (float) $rect['height']];
        $dark = 'dark' === $this->scheme;
        $custom = static fn (mixed $color): bool => null !== $color && 'auto' !== $color && '' !== $color;
        if ($custom($o['track-color'] ?? null)) {
            $this->fill($box($o['track']), [], $this->color($o['track-color']));
        }
        $thumb = $box($o['thumb']);
        $thumb = self::inset($thumb, array_fill(0, 4, min(2.0, $thumb[2] / 4, $thumb[3] / 4)));
        $radius = min($thumb[2], $thumb[3]) / 2;
        $this->fill($thumb, array_fill(0, 4, [$radius, $radius]), $custom($o['thumb-color'] ?? null) ? $this->color($o['thumb-color']) : ($dark ? [1.0, 1.0, 1.0, 0.35] : [0.0, 0.0, 0.0, 0.35]));
    }

    /**
     * @param array<string, mixed> $o
     */
    private function image(array $o): void
    {
        $box = [(float) $o['x'], (float) $o['y'], (float) $o['width'], (float) $o['height']];
        if ($box[2] <= 0 || $box[3] <= 0 || !$this->isVisible($box) || null === $id = $this->imageId($o)) {
            return;
        }
        $this->add(['o' => 'image', 'image' => $id, 'rect' => self::numbers($box)] + self::pixelated($o));
    }

    /**
     * @param array<string, mixed> $o
     */
    private function backgroundImage(array $o): void
    {
        $box = [(float) $o['x'], (float) $o['y'], (float) $o['width'], (float) $o['height']];
        if (isset($o['text-mask'])) {
            $this->textMask($o['text-mask'], $this->color('CanvasText'));

            return;
        }
        if (!$this->isVisible($box) || null === $visible = $this->visibleHere()) {
            return;
        }
        $x = self::tiles($o['pattern']['x'], $box[2], $visible[0] - $box[0], $visible[2] - $box[0]);
        $y = self::tiles($o['pattern']['y'], $box[3], $visible[1] - $box[1], $visible[3] - $box[1]);
        if (null === $x || null === $y) {
            return;
        }
        $touching = abs($x['step'] - $x['size']) < 0.01 && abs($y['step'] - $y['size']) < 0.01;
        if (!$touching && (float) $x['count'] * $y['count'] > self::MAX_TILES || null === $id = $this->imageId($o)) {
            return;
        }
        $tile = [$box[0] + $x['start'], $box[1] + $y['start'], $x['size'], $y['size']];
        // Not past its tiles: a host that fills with a pattern would repeat it there
        $left = max($box[0], $tile[0]);
        $top = max($box[1], $tile[1]);
        $box = [$left, $top, min($box[0] + $box[2], $tile[0] + ($x['count'] - 1) * $x['step'] + $x['size']) - $left, min($box[1] + $box[3], $tile[1] + ($y['count'] - 1) * $y['step'] + $y['size']) - $top];
        $this->add(['o' => 'tiles', 'image' => $id, 'rect' => self::numbers($box), 'tile' => self::numbers($tile), 'step' => self::numbers([$x['step'], $y['step']]), 'count' => [$x['count'], $y['count']]] + self::pixelated($o));
    }

    /**
     * @param array<string, mixed> $o
     */
    private function gradient(array $o): void
    {
        $box = [(float) $o['x'], (float) $o['y'], (float) $o['width'], (float) $o['height']];
        $model = $o['gradient'];
        if (isset($o['text-mask'])) {
            // The middle of the gradient, which text cannot be filled with
            $this->textMask($o['text-mask'], self::unmodel(GradientGeometry::sample(['repeating' => false] + $model, $model['center'][0], $model['center'][1])));

            return;
        }
        if (!$this->isVisible($box) || !$model['stops'] || null === $visible = $this->visibleHere()) {
            return;
        }
        $whole = ['start' => 0.0, 'size' => $box[2], 'step' => $box[2], 'count' => 1];
        $x = isset($o['pattern']) ? self::tiles($o['pattern']['x'], $box[2], $visible[0] - $box[0], $visible[2] - $box[0]) : $whole;
        $y = isset($o['pattern']) ? self::tiles($o['pattern']['y'], $box[3], $visible[1] - $box[1], $visible[3] - $box[1]) : ['size' => $box[3], 'step' => $box[3]] + $whole;
        if (null === $x || null === $y) {
            return;
        }
        // Tiles side by side along which the colors do not change are one
        if ('linear' === $model['kind']) {
            foreach ([0 => &$x, 1 => &$y] as $axis => &$tiles) {
                if (abs($model['direction'][$axis]) < 1e-9 && abs($tiles['step'] - $tiles['size']) < 1e-6) {
                    $tiles = ['size' => $tiles['step'] * $tiles['count'], 'count' => 1] + $tiles;
                }
            }
            unset($tiles);
        }
        $clipped = [$box[0] + $x['start'], $box[1] + $y['start'], $x['size'] + $x['step'] * ($x['count'] - 1), $y['size'] + $y['step'] * ($y['count'] - 1)] !== $box;
        if ($x['count'] * $y['count'] > self::MAX_GRADIENT_TILES) {
            return;
        }
        $clip = $clipped && ('conic' === $model['kind']);
        if ($clip) {
            $this->push('clip', ['x' => $box[0], 'y' => $box[1], 'width' => $box[2], 'height' => $box[3]]);
        }
        for ($row = 0; $row < $y['count']; ++$row) {
            for ($column = 0; $column < $x['count']; ++$column) {
                $tile = [$box[0] + $x['start'] + $column * $x['step'], $box[1] + $y['start'] + $row * $y['step'], $x['size'], $y['size']];
                $left = max($tile[0], $box[0]);
                $top = max($tile[1], $box[1]);
                $rect = [$left, $top, min($tile[0] + $tile[2], $box[0] + $box[2]) - $left, min($tile[1] + $tile[3], $box[1] + $box[3]) - $top];
                if ($rect[2] > 0 && $rect[3] > 0 && $this->isVisible($rect) && !$this->full) {
                    $this->gradientTile($model, $tile, $rect);
                }
            }
        }
        if ($clip) {
            $this->pop();
        }
    }

    /**
     * @param array<string, mixed>              $model
     * @param array{float, float, float, float} $tile  Where the gradient is
     * @param array{float, float, float, float} $rect  The part of it that is drawn
     */
    private function gradientTile(array $model, array $tile, array $rect): void
    {
        $cx = $tile[0] + $model['center'][0];
        $cy = $tile[1] + $model['center'][1];
        if ('conic' === $model['kind']) {
            $this->conic($model, $tile, $rect, $cx, $cy);

            return;
        }
        $stops = $model['stops'];
        $first = $stops[0][1];
        $last = $stops[\count($stops) - 1][1];
        if ('radial' === $model['kind']) {
            [$rx, $ry] = $model['radii'];
            if ($rx <= 0 || $ry <= 0) {
                $this->fill($rect, [], self::unmodel($stops[\count($stops) - 1][0]));

                return;
            }
            $from = 0.0;
            $to = $model['repeating'] ? max(\array_map(static fn (array $corner): float => hypot(($corner[0] - $cx) / $rx, ($corner[1] - $cy) / $ry), [[$rect[0], $rect[1]], [$rect[0] + $rect[2], $rect[1]], [$rect[0], $rect[1] + $rect[3]], [$rect[0] + $rect[2], $rect[1] + $rect[3]]])) : max($last, 1e-6);
        } else {
            $from = $model['repeating'] ? min(0.0, $first) : $first;
            $to = $model['repeating'] ? 1.0 : $last;
        }
        if ($to - $from < 1e-6) {
            $to = $from + 1e-6;
        }
        $encoded = $this->stops($model, $from, $to);
        $geometry = 'radial' === $model['kind']
            ? ['ellipse' => self::numbers([$cx, $cy, $rx * $to, $ry * $to])]
            : ['line' => self::numbers([
                $cx + $model['direction'][0] * $model['length'] * ($from - 0.5), $cy + $model['direction'][1] * $model['length'] * ($from - 0.5),
                $cx + $model['direction'][0] * $model['length'] * ($to - 0.5), $cy + $model['direction'][1] * $model['length'] * ($to - 0.5),
            ])];
        $this->add(['o' => 'gradient', 'rect' => self::numbers($rect)] + $geometry + ['stops' => $encoded]);
    }

    /**
     * A conic gradient, as wedges around its center: a host may have none.
     *
     * @param array<string, mixed>              $model
     * @param array{float, float, float, float} $tile
     * @param array{float, float, float, float} $rect
     */
    private function conic(array $model, array $tile, array $rect, float $cx, float $cy): void
    {
        $reach = 1.0 + hypot(max($cx - $rect[0], $rect[0] + $rect[2] - $cx), max($cy - $rect[1], $rect[1] + $rect[3] - $cy));
        $this->push('clip', ['x' => $rect[0], 'y' => $rect[1], 'width' => $rect[2], 'height' => $rect[3]]);
        $steps = 180;
        // The wedges are cut straight, at most 30 degrees at once: past the corners all the same
        $reach *= 1.04;
        $point = static fn (float $degrees): array => [$cx + $reach * sin(deg2rad($degrees)), $cy - $reach * cos(deg2rad($degrees))];
        $opaque = array_all($model['stops'], static fn (array $stop): bool => $stop[0][1] >= 1);
        $wedges = [];
        for ($step = 0; $step < $steps; ++$step) {
            $middle = $point($model['from'] + ($step + 0.5) * 360 / $steps);
            $color = self::rgba(self::unmodel(GradientGeometry::sample($model, $middle[0] - $tile[0], $middle[1] - $tile[1])));
            if ($wedges && $wedges[\count($wedges) - 1][1] === $color) {
                continue;
            }
            $wedges[] = [$step, $color];
        }
        foreach ($wedges as $index => [$step, $color]) {
            if ($color[3] <= 0) {
                continue;
            }
            // Under the next one, so that nothing shows through between them
            $end = min($steps, ($wedges[$index + 1][0] ?? $steps) + ($opaque ? 1 : 0));
            $points = [[$cx, $cy]];
            for ($at = $step; $at < $end; $at += 15) {
                $points[] = $point($model['from'] + $at * 360 / $steps);
            }
            $points[] = $point($model['from'] + $end * 360 / $steps);
            $this->add(['o' => 'poly', 'points' => self::flatten($points), 'color' => $color]);
        }
        $this->pop();
    }

    /**
     * The colors of a gradient between two positions, as stops from 0 to 1 that plain sRGB goes between.
     *
     * @param array<string, mixed> $model
     *
     * @return list<array{int|float, array{int, int, int, int|float}}>
     */
    private function stops(array $model, float $from, float $to): array
    {
        $stops = $model['stops'];
        $first = $stops[0][1];
        $span = $stops[\count($stops) - 1][1] - $first;
        $turns = [0.0];
        if ($model['repeating'] && $span > 1e-6) {
            $turns = [];
            $start = floor(($from - $first) / $span);
            $end = min($start + 256, ceil(($to - $first) / $span));
            for ($turn = $start; $turn < $end; ++$turn) {
                $turns[] = $turn * $span;
            }
        }
        $all = [];
        foreach ($turns as $shift) {
            foreach ($stops as $index => $stop) {
                if (\count($all) >= self::MAX_STOPS) {
                    break 2;
                }
                if ($index > 0) {
                    $before = $stops[$index - 1];
                    // Colors with alpha, or of another space, do not mix the way hosts mix them
                    if ($stop[1] > $before[1] && ('srgb' !== $model['space'] || $stop[0][1] !== $before[0][1])) {
                        for ($step = 1; $step < 12; ++$step) {
                            $t = $step / 12;
                            $all[] = [$shift + $before[1] + ($stop[1] - $before[1]) * $t, ColorSpace::interpolate($model['space'], $model['hue'], $before[0], $stop[0], $t)];
                        }
                    }
                }
                $all[] = [$shift + $stop[1], $stop[0]];
            }
        }

        $encoded = [];
        $previous = null;
        foreach ($all as [$at, $color]) {
            $position = ($at - $from) / ($to - $from);
            if ($position < 0) {
                $previous = [$position, $color];
                continue;
            }
            if (!$encoded && $position > 0 && null !== $previous) {
                // The color where the host starts
                $encoded[] = [0, self::rgba(self::unmodel(self::mix($previous[1], $color, -$previous[0] / ($position - $previous[0]))))];
            }
            if ($position > 1) {
                if (null !== $previous && $position > $previous[0]) {
                    $encoded[] = [1, self::rgba(self::unmodel(self::mix($previous[1], $color, (1 - $previous[0]) / ($position - $previous[0]))))];
                }
                break;
            }
            $encoded[] = [self::number($position, 5), self::rgba(self::unmodel($color))];
            $previous = [$position, $color];
        }
        if (!$encoded) {
            $encoded[] = [0, self::rgba(self::unmodel($previous[1] ?? $stops[0][0]))];
        }
        if (1 === \count($encoded)) {
            $encoded[] = [1, $encoded[0][1]];
        }

        return $encoded;
    }

    /**
     * Text its background fills: in one color, which hosts draw.
     *
     * @param list<array<string, mixed>>        $texts
     * @param array{float, float, float, float} $color
     */
    private function textMask(array $texts, array $color): void
    {
        foreach ($texts as $text) {
            if ($this->full) {
                return;
            }
            $matrix = $text['matrix'] ?? [1, 0, 0, 1, 0, 0];
            $this->push('transform', ['matrix' => $matrix]);
            $this->text(['color' => [[$color[0], $color[1], $color[2]], $color[3]], 'text-decoration-line' => 'none'] + $text);
            $this->pop();
        }
    }

    /**
     * @param array{float, float, float, float} $box
     * @param list<array{float, float}>         $radii
     * @param array{float, float, float, float} $color
     */
    private function fill(array $box, array $radii, array $color): void
    {
        $box = \array_map(\floatval(...), $box);
        if ($box[2] > 0 && $box[3] > 0 && $color[3] > 0 && $this->isVisible($box)) {
            $this->add(['o' => 'fill', 'rect' => self::numbers($box)] + self::corners('radii', $box, $radii) + ['color' => self::rgba($color)]);
        }
    }

    /**
     * @param array{float, float, float, float} $outer
     * @param list<array{float, float}>         $outerRadii
     * @param array{float, float, float, float} $inner
     * @param list<array{float, float}>         $innerRadii
     * @param array{float, float, float, float} $color
     */
    private function ring(array $outer, array $outerRadii, array $inner, array $innerRadii, array $color): void
    {
        if ($inner[2] <= 0 || $inner[3] <= 0) {
            $this->fill($outer, $outerRadii, $color);
        } elseif ($color[3] > 0 && $this->isVisible($outer)) {
            $this->add(['o' => 'ring', 'rect' => self::numbers($outer)] + self::corners('radii', $outer, $outerRadii)
                + ['inner' => self::numbers($inner)] + self::corners('innerRadii', $inner, $innerRadii) + ['color' => self::rgba($color)]);
        }
    }

    /**
     * @param array<string, mixed> $o
     */
    private function imageId(array $o): ?string
    {
        $data = $o['data'] ?? null;
        $mime = $o['mime-type'] ?? 'application/octet-stream';
        if (!\is_string($data) || '' === $data || \strlen($data) > self::MAX_IMAGE_BYTES || 'image/svg+xml' === $mime && !$this->svg) {
            return null;
        }
        $id = hash('xxh128', $mime.$data);
        $this->images[$id] = [$mime, $data];

        return $id;
    }

    /**
     * The tiles of a background that show in a box, on one axis.
     *
     * @param array{start: int|float, size: int|float, step: int|float, count: int|float|null, ...} $axis
     * @param float                                                                                 $from The first point of the box that is seen, from its start
     * @param float                                                                                 $to   The last one
     *
     * @return array{start: float, size: float, step: float, count: int}|null
     */
    private static function tiles(array $axis, float $length, float $from, float $to): ?array
    {
        $size = (float) $axis['size'];
        $step = (float) $axis['step'];
        if ($size <= 0 || $step <= 0 || $length <= 0) {
            return null;
        }
        $start = (float) $axis['start'];
        $from = max(0.0, $from);
        $to = min($length, $to);
        if ($to <= $from || ($to - $from) / $step > 1e6) {
            return null;
        }
        $first = (int) floor(($from - $start - $size) / $step + 1e-6) + 1;
        $last = (int) ceil(($to - $start) / $step - 1e-6) - 1;
        if (null !== $axis['count'] && !isset($axis['period'])) {
            $first = max(0, $first);
            $last = min((int) $axis['count'] - 1, $last);
        }

        return $last < $first ? null : ['start' => $start + $first * $step, 'size' => $size, 'step' => $step, 'count' => $last - $first + 1];
    }

    /**
     * @param array<string, mixed> $o
     *
     * @return list<array{float, float}>
     */
    private function radii(array $o): array
    {
        return \array_map(static fn (array $radius): array => [(float) $radius[0], (float) $radius[1]], $o['radii'] ?? []);
    }

    /**
     * @param array{float, float, float, float} $box
     *
     * @return array{float, float, float, float} Its left, top, right and bottom on the surface
     */
    private function bounds(array $box): array
    {
        [$a, $b, $c, $d, $e, $f] = $this->matrix;
        if (1.0 === $a && 0.0 === $b && 0.0 === $c && 1.0 === $d) {
            return [$box[0] + $e, $box[1] + $f, $box[0] + $box[2] + $e, $box[1] + $box[3] + $f];
        }
        $x = $y = [];
        foreach ([[$box[0], $box[1]], [$box[0] + $box[2], $box[1]], [$box[0], $box[1] + $box[3]], [$box[0] + $box[2], $box[1] + $box[3]]] as [$px, $py]) {
            $x[] = $a * $px + $c * $py + $e;
            $y[] = $b * $px + $d * $py + $f;
        }

        return [min($x), min($y), max($x), max($y)];
    }

    /**
     * @param array{float, float, float, float} $box
     */
    private function isVisible(array $box): bool
    {
        [$left, $top, $right, $bottom] = $this->bounds(\array_map(\floatval(...), $box));

        return $right > $this->visible[0] && $left < $this->visible[2] && $bottom > $this->visible[1] && $top < $this->visible[3];
    }

    /**
     * @param string|array{array{float, float, float}, float} $color
     *
     * @return array{float, float, float, float}
     */
    private function color(string|array $color): array
    {
        if (\is_array($color)) {
            return self::unmodel($color);
        }

        return $this->colors[$color] ??= self::unmodel(ColorValue::parse('default' === $color ? 'CanvasText' : $color, $this->scheme, null === $this->colorLookup ? null : fn (string $name): ?array => ($this->colorLookup)($name, $this->scheme)) ?: [[0.0, 0.0, 0.0], 'none' === $color ? 0.0 : 1.0]);
    }

    /**
     * @param array{array{float, float, float}, float} $color
     *
     * @return array{float, float, float, float}
     */
    private static function unmodel(array $color): array
    {
        $clamp = static fn (float $value): float => max(0.0, min(1.0, $value));
        [$red, $green, $blue] = min($color[0]) < 0 || max($color[0]) > 1 ? ColorSpace::mapToSrgbGamut($color[0]) : $color[0];

        return [$clamp($red), $clamp($green), $clamp($blue), $clamp($color[1])];
    }

    /**
     * @param array{array{float, float, float}, float} $from
     * @param array{array{float, float, float}, float} $to
     *
     * @return array{array{float, float, float}, float}
     */
    private static function mix(array $from, array $to, float $t): array
    {
        return [\array_map(static fn (float $a, float $b): float => $a + ($b - $a) * $t, $from[0], $to[0]), $from[1] + ($to[1] - $from[1]) * $t];
    }

    /**
     * The darker color of the sides in the shade of a border with relief, lighter for a color that cannot be darker.
     *
     * @param array{float, float, float, float} $color
     *
     * @return array{float, float, float, float}
     */
    private static function shade(array $color): array
    {
        if (max($color[0], $color[1], $color[2]) < 0.25) {
            return [$color[0] + 0.3, $color[1] + 0.3, $color[2] + 0.3, $color[3]];
        }

        return [$color[0] * 0.6, $color[1] * 0.6, $color[2] * 0.6, $color[3]];
    }

    /**
     * @param array{float, float, float, float} $box
     * @param list<float>                       $widths Top, right, bottom, left
     *
     * @return array{float, float, float, float}
     */
    private static function inset(array $box, array $widths): array
    {
        return [$box[0] + $widths[3], $box[1] + $widths[0], max(0.0, $box[2] - $widths[1] - $widths[3]), max(0.0, $box[3] - $widths[0] - $widths[2])];
    }

    /**
     * @param list<array{float, float}> $radii
     * @param list<float>               $widths
     *
     * @return list<array{float, float}>
     */
    private static function insetRadii(array $radii, array $widths): array
    {
        $inset = [];
        foreach ($radii as $corner => [$x, $y]) {
            $inset[] = [max(0.0, $x - $widths[0 === $corner || 3 === $corner ? 3 : 1]), max(0.0, $y - $widths[$corner < 2 ? 0 : 2])];
        }

        return $inset;
    }

    /**
     * The radii of a box that has some, fitted to it.
     *
     * @param array{float, float, float, float} $box
     * @param list<array{float, float}>         $radii
     *
     * @return array<string, list<int|float>>
     */
    private static function corners(string $name, array $box, array $radii): array
    {
        if (4 !== \count($radii) || !array_any($radii, static fn (array $radius): bool => $radius[0] > 0 && $radius[1] > 0)) {
            return [];
        }
        $fit = 1.0;
        foreach ([[$box[2], $radii[0][0] + $radii[1][0]], [$box[2], $radii[3][0] + $radii[2][0]], [$box[3], $radii[0][1] + $radii[3][1]], [$box[3], $radii[1][1] + $radii[2][1]]] as [$room, $sum]) {
            $fit = $sum > $room && $sum > 0 ? min($fit, $room / $sum) : $fit;
        }

        return [$name => self::numbers(\array_map(static fn (float $radius): float => $radius * $fit, array_merge(...$radii)))];
    }

    /**
     * @param array<string, mixed> $o
     *
     * @return array{pixelated?: true}
     */
    private static function pixelated(array $o): array
    {
        return \in_array(strtolower(trim($o['image-rendering'] ?? 'auto')), ['pixelated', 'crisp-edges'], true) ? ['pixelated' => true] : [];
    }

    /**
     * @param array{float, float, float, float, float, float} $m
     * @param array{float, float, float, float, float, float} $n
     *
     * @return array{float, float, float, float, float, float}
     */
    private static function multiply(array $m, array $n): array
    {
        return [
            $m[0] * $n[0] + $m[2] * $n[1], $m[1] * $n[0] + $m[3] * $n[1],
            $m[0] * $n[2] + $m[2] * $n[3], $m[1] * $n[2] + $m[3] * $n[3],
            $m[0] * $n[4] + $m[2] * $n[5] + $m[4], $m[1] * $n[4] + $m[3] * $n[5] + $m[5],
        ];
    }

    /**
     * @param list<array{float, float}> $points
     *
     * @return list<int|float>
     */
    private static function flatten(array $points): array
    {
        return self::numbers(array_merge(...$points));
    }

    /**
     * @param list<int|float> $values
     *
     * @return list<int|float>
     */
    private static function numbers(array $values): array
    {
        return \array_map(static fn (int|float $value): int|float => self::number((float) $value), $values);
    }

    /**
     * A box with a color, like the encoded operations have them.
     *
     * @param array{int, int, int, int|float} $color
     *
     * @return array<string, mixed>
     */
    public static function background(float $width, float $height, array $color): array
    {
        return ['o' => 'fill', 'rect' => [0, 0, self::number($width), self::number($height)], 'color' => $color];
    }

    /**
     * A number as short as drawing needs: an integer when it is one.
     */
    private static function number(int|float $value, int $precision = 2): int|float
    {
        $rounded = round((float) $value, $precision);

        return floor($rounded) === $rounded && abs($rounded) < 1e9 ? (int) $rounded : $rounded;
    }

    /**
     * @param array{float, float, float, float} $color
     *
     * @return array{int, int, int, int|float}
     */
    private static function rgba(array $color): array
    {
        return [(int) round($color[0] * 255), (int) round($color[1] * 255), (int) round($color[2] * 255), self::number($color[3], 3)];
    }
}
