<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Style;

/**
 * Describes the terminal and the user preferences that media queries test.
 *
 * The application sets it, for instance from its settings; the size of the
 * viewport comes from the widget the document renders in.
 *
 * @experimental
 */
final class MediaContext
{
    /** 24-bit colors, the default */
    public const TRUE_COLORS = 16777216;

    /**
     * @param CellSize|null $cellSize   The pixel size of a cell, null when the terminal did not tell
     * @param bool          $textSizing Whether the terminal draws text larger, with the text sizing protocol of kitty (OSC 66), for font-size
     */
    public function __construct(
        public readonly ColorScheme $colorScheme = ColorScheme::Dark,
        public readonly Density $density = Density::Regular,
        public readonly bool $highContrast = false,
        public readonly bool $forcedColors = false,
        public readonly bool $reducedMotion = false,
        public readonly ?CellSize $cellSize = null,
        public readonly bool $pointer = false,
        public readonly int $colors = self::TRUE_COLORS,
        public readonly bool $textSizing = false,
    ) {
    }

    /**
     * Creates a context from the conventional environment variables.
     *
     * NO_COLOR (https://no-color.org) forces colors off, and COLORFGBG, set
     * by several terminals, tells whether the background is light.
     *
     * A provided array replaces the process environment; omitted variables are treated as unset.
     *
     * @param array<string, string|false> $env
     */
    public static function fromEnvironment(?array $env = null): self
    {
        $get = static fn (string $name): string => (string) (null === $env ? getenv($name) : ($env[$name] ?? ''));
        $scheme = ColorScheme::Dark;
        if ('' !== $colorFgBg = $get('COLORFGBG')) {
            $background = (int) substr($colorFgBg, (int) strrpos($colorFgBg, ';') + 1);
            if (7 === $background || 15 === $background) {
                $scheme = ColorScheme::Light;
            }
        }
        // COLORTERM says true colors; TERM says 256 colors; a terminal saying neither may still have them
        $colors = self::TRUE_COLORS;
        if (!preg_match('/^(?:truecolor|24bit)$/i', $get('COLORTERM'))) {
            $term = $get('TERM');
            if (str_contains($term, '256color')) {
                $colors = 256;
            } elseif (\in_array($term, ['linux', 'xterm', 'xterm-color', 'vt100', 'vt220', 'screen', 'ansi', 'cygwin'], true)) {
                $colors = 16;
            }
        }

        return (new self())->withColorScheme($scheme)->withForcedColors('' !== $get('NO_COLOR'))->withColors($colors);
    }

    public function withColorScheme(ColorScheme $colorScheme): self
    {
        return $this->with(['colorScheme' => $colorScheme]);
    }

    public function withDensity(Density $density): self
    {
        return $this->with(['density' => $density]);
    }

    public function withHighContrast(bool $highContrast = true): self
    {
        return $this->with(['highContrast' => $highContrast]);
    }

    public function withForcedColors(bool $forcedColors = true): self
    {
        return $this->with(['forcedColors' => $forcedColors]);
    }

    public function withReducedMotion(bool $reducedMotion = true): self
    {
        return $this->with(['reducedMotion' => $reducedMotion]);
    }

    public function withCellSize(?CellSize $cellSize): self
    {
        return $this->with(['cellSize' => $cellSize]);
    }

    /**
     * Tells that the terminal draws text larger with the text sizing protocol of kitty (OSC 66), which font-size
     * then uses; the application knows it, like when it runs in kitty 0.40 or later: no terminal is asked.
     */
    public function withTextSizing(bool $textSizing = true): self
    {
        return $this->with(['textSizing' => $textSizing]);
    }

    /**
     * Tells whether the application tracks the mouse: then (hover: hover) and (pointer: fine) match.
     */
    public function withPointer(bool $pointer = true): self
    {
        return $this->with(['pointer' => $pointer]);
    }

    /**
     * Sets the number of colors of the terminal: 16, 256, or MediaContext::TRUE_COLORS.
     */
    public function withColors(int $colors): self
    {
        return $this->with(['colors' => max(2, $colors)]);
    }

    /**
     * @param array{colorScheme?: ColorScheme, density?: Density, highContrast?: bool, forcedColors?: bool, reducedMotion?: bool, cellSize?: CellSize|null, pointer?: bool, colors?: int, textSizing?: bool} $values
     */
    private function with(array $values): self
    {
        return new self(
            $values['colorScheme'] ?? $this->colorScheme,
            $values['density'] ?? $this->density,
            $values['highContrast'] ?? $this->highContrast,
            $values['forcedColors'] ?? $this->forcedColors,
            $values['reducedMotion'] ?? $this->reducedMotion,
            \array_key_exists('cellSize', $values) ? $values['cellSize'] : $this->cellSize,
            $values['pointer'] ?? $this->pointer,
            $values['colors'] ?? $this->colors,
            $values['textSizing'] ?? $this->textSizing,
        );
    }
}
