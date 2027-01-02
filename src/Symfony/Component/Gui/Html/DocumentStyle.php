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

use Symfony\Component\HtmlRenderer\Css\HtmlUserAgent;

/**
 * The default look of documents in a window: the style sheet of browsers, with
 * the font of the system for controls, and the colors of the window.
 *
 * @internal
 */
final class DocumentStyle
{
    private const COLORS = [
        'light' => ['canvas' => '#ffffff', 'canvastext' => '#000000', 'field' => '#ffffff', 'fieldtext' => '#000000', 'buttonface' => '#efefef', 'buttontext' => '#000000', 'buttonborder' => '#767676'],
        'dark' => ['canvas' => '#1e1e1e', 'canvastext' => '#e8e8e8', 'field' => '#2c2c2e', 'fieldtext' => '#ffffff', 'buttonface' => '#3a3a3c', 'buttontext' => '#ffffff', 'buttonborder' => '#858585'],
    ];

    /** Controls in the room native ones need */
    private const CONTROLS = <<<'CSS'
        sub, sup { font-size: smaller }
        sub { vertical-align: sub }
        sup { vertical-align: super }
        small { font-size: smaller }
        big { font-size: larger }
        mark { background-color: Mark; color: MarkText }
        hr { color: gray }
        dialog, [popover] { background-color: Canvas; color: CanvasText; border: 1px solid ButtonBorder; padding: 16px }
        [popover] { padding: 4px }
        input, select, textarea, button { font: 13.333px/normal system-ui; border: 1px solid ButtonBorder; background-color: Field; color: FieldText; padding: 3px 4px; margin: 0; letter-spacing: normal; word-spacing: normal; text-transform: none; text-indent: 0 }
        textarea { font-family: monospace; white-space: pre-wrap }
        select { padding-inline-end: 22px }
        select[multiple], select[size] { padding: 2px 4px }
        button, input[type=button], input[type=submit], input[type=reset] { background-color: ButtonFace; color: ButtonText; padding: 3px 12px; text-align: center }
        input[type=checkbox], input[type=radio] { box-sizing: border-box; width: 16px; height: 16px; margin: 2px 4px; padding: 0; line-height: 14px; text-align: center; vertical-align: -4px }
        input[type=radio] { border-radius: 50% }
        input[type=range] { box-sizing: border-box; width: 130px; height: 20px; padding: 0 }
        CSS;

    /**
     * @param 'light'|'dark' $scheme
     */
    public static function getStyleSheet(string $scheme): string
    {
        return 'html { color-scheme: '.$scheme." }\n".HtmlUserAgent::DOCUMENT."\n".self::CONTROLS;
    }

    /**
     * The value of a system color, for those that are not the ones of HtmlRenderer.
     *
     * @return array{array{float, float, float}, float}|null
     */
    public static function lookUpColor(string $name, string $scheme): ?array
    {
        $color = self::COLORS['dark' === $scheme ? 'dark' : 'light'][strtolower($name)] ?? null;

        return null === $color ? null : [\array_map(static fn (string $channel): float => hexdec($channel) / 255, str_split(substr($color, 1), 2)), 1.0];
    }

    /**
     * The color behind a document, as hosts take it.
     *
     * @param 'light'|'dark' $scheme
     *
     * @return array{int, int, int, int}
     */
    public static function canvas(string $scheme): array
    {
        $color = self::COLORS[$scheme]['canvas'];

        return [(int) hexdec(substr($color, 1, 2)), (int) hexdec(substr($color, 3, 2)), (int) hexdec(substr($color, 5, 2)), 1];
    }

    /**
     * The scheme of a document: that of the window if it supports it.
     *
     * @param string         $supported The computed color-scheme of its root
     * @param 'light'|'dark' $preferred
     *
     * @return 'light'|'dark'
     */
    public static function usedScheme(string $supported, string $preferred): string
    {
        $schemes = array_intersect(preg_split('/\s+/', strtolower($supported), -1, \PREG_SPLIT_NO_EMPTY), ['light', 'dark']);

        return !$schemes ? 'light' : (\in_array($preferred, $schemes, true) ? $preferred : reset($schemes));
    }

    /**
     * Whether computed values are those the style sheet gives a control in a scheme.
     *
     * @param array<string, string> $style
     * @param 'light'|'dark'        $scheme
     * @param bool                  $round  Whether its corners are round by default
     */
    public static function isPlainControl(array $style, bool $button, string $scheme, bool $round = false): bool
    {
        $colors = self::COLORS[$scheme];
        if ($colors[$button ? 'buttonface' : 'field'] !== strtolower($style['background-color'] ?? '') || 'none' !== strtolower($style['background-image'] ?? 'none')) {
            return false;
        }
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            if ('solid' !== ($style['border-'.$side.'-style'] ?? '') || 1.0 !== (float) ($style['border-'.$side.'-width'] ?? 0) || $colors['buttonborder'] !== strtolower($style['border-'.$side.'-color'] ?? '')) {
                return false;
            }
        }

        return $round || !array_any(['top-left', 'top-right', 'bottom-right', 'bottom-left'], static fn (string $corner): bool => (float) ($style['border-'.$corner.'-radius'] ?? 0) > 0);
    }
}
