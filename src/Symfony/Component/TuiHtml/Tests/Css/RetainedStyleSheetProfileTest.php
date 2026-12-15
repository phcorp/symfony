<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class RetainedStyleSheetProfileTest extends TestCase
{
    public function testInheritance()
    {
        $css = ':root { --accent: cyan; color: red } .box { padding: 1; border: 1px solid var(--accent) } tui-text { background: var(--accent) }';
        $session = (new HtmlRenderer())->createSession('<style>'.$css.'</style><div class="box" id="box"><tui-text id="text">x</tui-text></div>', new RenderingContext(640, 384));
        $widget = new DocumentWidget($session);
        $widget->setMediaContext(new MediaContext());
        $widget->render(new RenderContext(80, 24));
        $result = $session->render();
        $text = $session->getDocument()->getElementById('text');
        $box = $session->getDocument()->getElementById('box');
        $style = $result->getComputedStyle($text);
        self::assertSame('red', $style['color']);
        self::assertArrayNotHasKey('padding-top', $this->authorDeclarations($session, $text));
        self::assertSame('cyan', $result->getComputedStyle($box)['border-top-color']);
        self::assertSame('cyan', $style['background-color']);
        self::assertSame(16.0, $result->getBounds($text)[0]->x);
        self::assertSame(32.0, $result->getBounds($text)[0]->y);
    }

    public function testMediaChangesRematch()
    {
        $css = '.x { color: light-dark(red, blue) } @media (max-width: 40) { .x { font-weight: bold } } @media (prefers-color-scheme: light) { .x { font-style: italic } }';
        $session = (new HtmlRenderer())->createSession('<style>'.$css.'</style><tui-text class="x" id="text">x</tui-text>', new RenderingContext(640, 384));
        $widget = new DocumentWidget($session);
        $text = $session->getDocument()->getElementById('text');
        foreach ([[80, ColorScheme::Dark, '#0000ff', '400', 'normal'], [30, ColorScheme::Dark, '#0000ff', '700', 'normal'], [80, ColorScheme::Light, '#ff0000', '400', 'italic']] as [$columns, $scheme, $color, $weight, $slant]) {
            $widget->setMediaContext(new MediaContext($columns, 24, $scheme));
            $widget->render(new RenderContext($columns, 24));
            $style = $session->render()->getComputedStyle($text);
            self::assertSame($color, $style['color']);
            self::assertSame($weight, $style['font-weight']);
            self::assertSame($slant, $style['font-style']);
            self::assertSame($columns * 8.0, $session->getContext()->width);
        }
    }

    public function testMediaAttributeOfASource()
    {
        $session = (new HtmlRenderer())->createSession('<style media="(min-width: 100)">.x { color: red }</style><tui-text class="x" id="text">x</tui-text>', new RenderingContext(640, 384));
        $widget = new DocumentWidget($session);
        $text = $session->getDocument()->getElementById('text');
        $widget->setMediaContext(new MediaContext(80));
        $widget->render(new RenderContext(80, 24));
        self::assertSame([], $this->authorDeclarations($session, $text));
        $widget->setMediaContext(new MediaContext(120));
        $widget->render(new RenderContext(120, 24));
        self::assertSame('red', $session->render()->getComputedStyle($text)['color']);
    }

    public function testExplicitInheritPreservesTheOriginalUnitlessPadding()
    {
        foreach (Density::cases() as $density) {
            $css = '.root { padding: 2 } tui-text { padding: inherit; color: inherit }';
            $session = (new HtmlRenderer())->createSession('<style>'.$css.'</style><div class="root"><tui-text id="text">x</tui-text></div>', new RenderingContext(640, 384));
            $document = $session->getDocument();
            $source = $document->saveHtml();
            $widget = new DocumentWidget($session);
            $widget->setDensity($density)->setMediaContext(new MediaContext(80, 24, ColorScheme::Dark, $density));
            $widget->render(new RenderContext(80, 24));
            $text = $document->getElementById('text');
            $result = $session->render();
            self::assertSame('2', $result->getComputedStyle($text)['padding-top']);
            self::assertSame(80.0, $result->getBounds($text)[0]->height, 'Two terminal padding rows on each side plus one content row.');
            self::assertSame('#e5e5e5', $result->getComputedStyle($text->parentElement)['color']);
            self::assertSame('#e5e5e5', $result->getComputedStyle($text)['color']);
            self::assertSame($text, $document->getElementById('text'));
            self::assertSame($source, $document->saveHtml());
        }
    }

    private function authorDeclarations(RenderSession $session, \Dom\Element $element): array
    {
        $context = $session->getContext();
        $resolver = new StyleResolver($context->resourceLoader, $context->defaultFont, $context->textMeasurer, $context->mediaFeatures, $context->userAgentStylesheet, $context->colors, $context->colorLookup, null, $context->layoutMetrics, $context->allowUnitlessLengths);
        $resolver->resolve($session->getDocument(), $context->width, $context->height);

        return array_filter($resolver->getCascadeRecord($element)['declarations'], static fn (array $record): bool => 'author' === $record['origin']);
    }
}
