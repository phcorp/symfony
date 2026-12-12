<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\BrowserReference;

use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;

final class RecordedTextMeasurer implements TextMeasurerInterface
{
    public function __construct(private readonly array $measurements, private readonly array $normalMetrics = [])
    {
    }

    public function measure(string $text, FontStyle $font): TextMetrics
    {
        $family = strtolower(trim(preg_replace('/\s+/', ' ', preg_replace('/\s*,\s*/', ',', str_replace(['"', "'"], '', $font->family)))));
        $key = json_encode([$family, $font->size, $font->weight, $font->direction, $font->style, $font->letterSpacing, $font->wordSpacing], \JSON_THROW_ON_ERROR);
        if (!isset($this->measurements[$key]) || !\array_key_exists($text, $this->measurements[$key])) {
            throw new \LogicException(\sprintf('Chrome did not record typography "%s" for text "%s".', $key, json_encode($text, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)));
        }
        [$width, $ascent, $descent] = $this->measurements[$key][$text];

        if (!isset($this->normalMetrics[$key]['lineHeight'])) {
            throw new \LogicException(\sprintf('Chrome did not record a normal line height for typography "%s".', $key));
        }

        return new TextMetrics($width, $ascent, $descent, null, null, $this->normalMetrics[$key]['lineHeight']);
    }
}
