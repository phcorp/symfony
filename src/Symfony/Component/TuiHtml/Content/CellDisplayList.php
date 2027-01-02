<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Content;

use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\Tui\Render\SgrCodec;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\TuiHtml\Exception\InvalidArgumentException;
use Symfony\Component\TuiHtml\Internal\TerminalColor;
use Symfony\Component\TuiHtml\Internal\TerminalHyperlink;
use Symfony\Component\TuiHtml\Internal\TextMarkers;
use Symfony\Component\TuiHtml\Render\CellBuffer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

/**
 * @internal
 */
final class CellDisplayList
{
    public function __construct(private readonly TerminalTextMeasurer $metrics = new TerminalTextMeasurer())
    {
    }

    public function convert(array $lines, int $columns, int $rows, Color $foreground, Color $background): DisplayList
    {
        if ($columns < 1 || $rows < 1) {
            return new DisplayList();
        }
        foreach ($lines as $line) {
            if (preg_match('/\x1b[P^X]|\x1b_(?!pi:[cs])|\x1b\](?!8;)|\x1b\[[\x30-\x3f]*[\x20-\x2f]*[\x40-\x6c\x6e-\x7e]/', $line)) {
                throw new InvalidArgumentException('Native visual protocols require a portable content representation.');
            }
        }
        $buffer = new CellBuffer($columns, $rows, true);
        $buffer->writeAnsiLines($lines);
        $operations = [];
        foreach ($buffer->getCoveredCells() as $cell) {
            $attributes = $cell['attributes'];
            $fg = self::color($cell['foreground'], true) ?? $foreground;
            $bg = self::color($cell['background'], false);
            $geometry = ['x' => $cell['column'] * $this->metrics->cellWidth, 'y' => $cell['row'] * $this->metrics->cellHeight, 'width' => $cell['width'] * $this->metrics->cellWidth, 'height' => $this->metrics->cellHeight];
            if (null !== $bg) {
                $operations[] = ['type' => 'rectangle', ...$geometry, 'color' => $bg->toHex()];
            }
            $concealed = (bool) ($attributes & SgrCodec::ATTR_HIDDEN);
            if ($concealed && !($attributes & (SgrCodec::ATTR_REVERSE | SgrCodec::ATTR_UNDERLINE | SgrCodec::ATTR_DOUBLE_UNDERLINE | SgrCodec::ATTR_STRIKETHROUGH | SgrCodec::ATTR_OVERLINE))) {
                continue;
            }
            $decorations = [];
            foreach ([SgrCodec::ATTR_UNDERLINE => 'underline', SgrCodec::ATTR_DOUBLE_UNDERLINE => 'underline', SgrCodec::ATTR_STRIKETHROUGH => 'line-through', SgrCodec::ATTR_OVERLINE => 'overline', SgrCodec::ATTR_BLINK => 'blink'] as $flag => $name) {
                if ($attributes & $flag) {
                    $decorations[] = $name;
                }
            }
            $text = ['type' => 'text', ...$geometry, 'text' => $concealed ? str_repeat(' ', $cell['width']) : $cell['text'], 'color' => $fg->toHex(), 'font-size' => 16.0, 'font-weight' => $attributes & SgrCodec::ATTR_BOLD ? 700 : 400, 'font-style' => $attributes & SgrCodec::ATTR_ITALIC ? 'italic' : 'normal', 'text-decoration-line' => implode(' ', array_unique($decorations)) ?: 'none'];
            if ($concealed) {
                $text['concealed'] = true;
            }
            if ('' !== $cell['link']) {
                [$parameters, $href] = explode(';', $cell['link'], 2);
                $text['href'] = str_starts_with($parameters, TerminalHyperlink::FRAGMENT_LINK.':') && !str_starts_with($href, '#') ? '#'.$href : $href;
                foreach (explode(':', $parameters) as $parameter) {
                    if (str_starts_with($parameter, 'id=') && '' !== substr($parameter, 3)) {
                        $text['link-id'] = substr($parameter, 3);
                        break;
                    }
                }
            }
            // Parameters like 4:3;58:2::R:G:B: the style is a parameter of its own, not the channels of the color
            $underline = '' === $cell['underline'] ? [] : explode(';', $cell['underline']);
            $style = 0;
            foreach ($underline as $parameter) {
                // 4:3, also written 04:3 or 4:3:0
                $sub = explode(':', $parameter);
                if (isset($sub[1]) && 4 === (int) $sub[0]) {
                    $style = (int) $sub[1];
                }
            }
            $text['text-decoration-style'] = match (true) {
                2 === $style, (bool) ($attributes & SgrCodec::ATTR_DOUBLE_UNDERLINE) => 'double',
                3 === $style => 'wavy',
                4 === $style => 'dotted',
                5 === $style => 'dashed',
                default => 'solid',
            };
            if (null !== $color = self::underlineColor($underline)) {
                $text['text-decoration-color'] = $color->toHex();
            }
            if ($attributes & SgrCodec::ATTR_REVERSE) {
                $text['reverse'] = true;
            }
            if ($attributes & SgrCodec::ATTR_DIM) {
                $operations[] = ['type' => 'push-opacity', 'opacity' => 0.5];
            }
            $operations[] = $text;
            if ($attributes & SgrCodec::ATTR_DIM) {
                $operations[] = ['type' => 'pop-opacity'];
            }
        }
        if (null !== $cursor = $buffer->getCursorPosition()) {
            $operations[] = [
                'type' => 'caret',
                'x' => $cursor['col'] * $this->metrics->cellWidth,
                'y' => $cursor['row'] * $this->metrics->cellHeight,
                'width' => $this->metrics->cellWidth,
                'height' => $this->metrics->cellHeight,
                'color' => $buffer->getCursorAppearance()['color'] ?? $foreground->toHex(),
                'shape' => $buffer->getCursorAppearance()['shape'],
                'blink' => $buffer->getCursorAppearance()['blink'],
            ];
        }

        foreach ($lines as $row => $line) {
            foreach (TextMarkers::scaledPayloads($line) as [$column, $payload, $scale]) {
                $plain = TextMarkers::unscaledPayload($payload);
                $metrics = new TerminalTextMeasurer($this->metrics->cellWidth * $scale, $this->metrics->cellHeight * $scale);
                $display = new self($metrics)->convert([$plain], max(1, (int) ceil(($columns - $column) / $scale)), 1, $foreground, $background);
                foreach ($display as $operation) {
                    $operation['x'] += $column * $this->metrics->cellWidth;
                    $operation['y'] += $row * $this->metrics->cellHeight;
                    if ('text' === $operation['type']) {
                        $operation['font-size'] = 16.0 * $scale;
                    }
                    $operations[] = $operation;
                }
            }
        }

        return new DisplayList($operations);
    }

    /**
     * The color of an underline, given as 58:5:N, 58:2::R:G:B or 58:2:R:G:B, or with semicolons.
     *
     * @param list<string> $parameters The SGR parameters of the underline, like 4:3 and 58:5:1
     */
    private static function underlineColor(array $parameters): ?Color
    {
        foreach ($parameters as $i => $parameter) {
            if ('58' === $parameter) {
                return self::color('38;'.implode(';', \array_slice($parameters, $i + 1)), true);
            }
            if (str_starts_with($parameter, '58:')) {
                $color = TerminalColor::colonColor($parameter);

                return null === $color ? null : self::color('38;'.implode(';', \array_slice($color, 1)), true);
            }
        }

        return null;
    }

    private static function color(string $parameters, bool $foreground): ?Color
    {
        $parts = \array_map('intval', explode(';', $parameters));
        if (\count($parts) >= 5 && 2 === $parts[1]) {
            return Color::rgb($parts[2], $parts[3], $parts[4]);
        }
        if (\count($parts) >= 3 && 5 === $parts[1]) {
            return Color::palette($parts[2]);
        }

        return $foreground ? Color::fromSgrForeground($parts[0]) : Color::fromSgrBackground($parts[0]);
    }
}
