<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Html;

use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

/**
 * @experimental
 */
final class HtmlBuilder
{
    public function __construct(private readonly ?RenderingContext $context = null, private readonly HtmlRenderer $renderer = new HtmlRenderer(), private readonly TerminalTextMeasurer $metrics = new TerminalTextMeasurer())
    {
    }

    public function build(string|\Dom\HTMLDocument $html): HtmlView
    {
        $context = $this->context ?? new RenderingContext(640, 384, $this->metrics, null, new TerminalLayoutMetrics($this->metrics), new FontStyle('monospace', 16, $this->metrics->cellHeight));

        $view = new HtmlView($this->renderer->createSession($html, $context), $this->metrics);
        if (null === $this->context) {
            $view->getRoot()->adoptLayoutMetrics();
        }

        return $view;
    }
}
