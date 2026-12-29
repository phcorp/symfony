<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Fixtures;

use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class HtmlBuilderFactory
{
    public static function withoutDocumentSpacing(): HtmlBuilder
    {
        $ua = file_get_contents(\dirname(__DIR__, 2).'/Html/Resources/ua.css');
        $metrics = new TerminalTextMeasurer();

        return new HtmlBuilder(new RenderingContext(640, 384, $metrics, null, null, new FontStyle('monospace', 16, 16), [], '*{box-sizing:border-box}'.$ua));
    }
}
