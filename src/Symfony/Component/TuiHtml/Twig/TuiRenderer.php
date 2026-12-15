<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Twig;

use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Twig\Environment;

/**
 * Evaluates Twig templates before creating terminal document views.
 *
 * Configure Twig and optional Symfony UX TwigComponent services in the application.
 * Templates produce HTML; HtmlRenderer owns document rendering and interaction.
 *
 * @experimental
 */
final class TuiRenderer
{
    public function __construct(private readonly Environment $twig, private readonly HtmlBuilder $builder)
    {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function render(string $name, array $context = []): HtmlView
    {
        return $this->builder->build($this->twig->render($name, $context));
    }

    /**
     * @param array<string, mixed> $context
     */
    public function renderBlock(string $name, string $block, array $context = []): HtmlView
    {
        return $this->builder->build($this->twig->load($name)->renderBlock($block, $context));
    }
}
