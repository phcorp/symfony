<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class DisplayKeywordCaseTest extends TestCase
{
    #[DataProvider('usedDisplays')]
    public function testUsedDisplayKeywordsAreCaseInsensitive(string $source, string $expected)
    {
        $this->assertSame($expected, CssParser::display($source));
    }

    #[DataProvider('documents')]
    public function testInlineSheetAndVariableDisplaysHaveTheirLowercaseGeometryAndPaint(string $source, string $keyword, string $expected, int $width, int $height, int $resolution)
    {
        $document = \Dom\HTMLDocument::createFromString($this->html($source, $keyword, $expected));
        $before = $document->saveHtml();
        $target = $document->getElementById('target');
        $renderer = new HtmlRenderer();
        $context = new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]);
        $result = $renderer->render($document, $context);
        $reference = $renderer->render($this->html($source, $expected, $expected), $context);
        $this->assertSame($expected, $result->getComputedStyle($target)['display']);
        foreach ($document->querySelectorAll('[id]') as $element) {
            $id = $element->getAttribute('id');
            $bounds = static fn ($rect): array => [$rect->x, $rect->y, $rect->width, $rect->height];
            $this->assertSame(\array_map($bounds, $reference->getBounds($reference->getDocument()->getElementById($id))), \array_map($bounds, $result->getBounds($element)), $id);
        }
        $this->assertSame(json_encode($reference->getDisplayList()->getOperations(), \JSON_THROW_ON_ERROR), json_encode($result->getDisplayList()->getOperations(), \JSON_THROW_ON_ERROR));
        if ('variable' === $source) {
            $this->assertSame($keyword, $result->getComputedStyle($target)['--Mode']);
        }
        if ('contents' === $expected || 'none' === $expected) {
            $this->assertSame([], $result->getBounds($target));
        } elseif ('flex' === $expected) {
            $this->assertSame(40.0, $result->getBounds($document->getElementById('b'))[0]->x);
            $this->assertSame(0.0, $result->getBounds($document->getElementById('b'))[0]->y);
        } else {
            $text = implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text'));
            // Like Chrome, the disc is a shape, and the words beside it are painted apart
            $this->assertStringContainsString('MiXeDCase', $text);
            $this->assertNotEmpty($result->getBounds($target, 'marker'));
            $this->assertContains('rectangle', array_column($result->getDisplayList()->getOperations(), 'type'));
        }
        $this->assertSame($target, $document->getElementById('target'));
        $this->assertSame($before, $document->saveHtml());
    }

    #[DataProvider('animatedRoles')]
    public function testHiddenPrincipalAndPseudoAnimationsRespectKeywordCase(string $role, string $keyword)
    {
        $selector = '#target'.$role;
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>@keyframes pulse{from{opacity:0}to{opacity:1}}'.$selector.'{display:'.$keyword.';animation:pulse 1s linear infinite;content:"Hidden"}#target.shown'.$role.'{display:block}</style><div id="target">Visible</div><p>After</p>', new RenderingContext(390, 844));
        $target = $session->getDocument()->getElementById('target');
        $session->render();
        $this->assertFalse($session->isAnimating());
        $target->classList->add('shown');
        $session->invalidate();
        $session->render();
        $this->assertTrue($session->isAnimating());
        $target->classList->remove('shown');
        $session->invalidate();
        $session->render();
        $this->assertFalse($session->isAnimating());
    }

    public function testPseudoContentsDoesNotTakeItsOwnersUnusualElementPolicy()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#target::before{display:CoNtEnTs;content:"MiXeD Content"}</style><select id="target"><option>Value</option></select>');
        $resolver = new StyleResolver();
        $resolver->resolve($document, 768, 1024);
        $pseudo = $resolver->getPseudoStyle($document->getElementById('target'), 'before');
        $this->assertSame('contents', $pseudo['display']);
        $this->assertSame('"MiXeD Content"', $pseudo['content']);
    }

    public static function usedDisplays(): iterable
    {
        foreach (['none', 'contents', 'block', 'inline', 'inline-block', 'flex', 'inline-flex', 'grid', 'inline-grid', 'table', 'inline-table', 'table-row', 'table-cell', 'flow-root'] as $keyword) {
            yield $keyword => [strtoupper($keyword), $keyword];
        }
        yield 'list item' => ['LiSt-ItEm', 'block'];
        yield 'legacy box' => ['-WEBKIT-BOX', 'block'];
        yield 'multi keyword' => ['INLINE FLEX', 'inline-flex'];
    }

    public static function documents(): iterable
    {
        foreach (['inline', 'sheet', 'variable'] as $source) {
            foreach (['NoNe' => 'none', 'CoNtEnTs' => 'contents', 'FlEx' => 'flex', 'LiSt-ItEm' => 'list-item'] as $keyword => $expected) {
                foreach (['mobile' => [390, 844], 'tablet' => [768, 1024], 'desktop' => [1440, 900]] as $viewport => [$width, $height]) {
                    foreach ([1, 2] as $resolution) {
                        yield $source.' '.$keyword.' '.$viewport.' @'.$resolution => [$source, $keyword, $expected, $width, $height, $resolution];
                    }
                }
            }
        }
    }

    public static function animatedRoles(): iterable
    {
        foreach (['principal' => '', 'pseudo' => '::before'] as $name => $role) {
            foreach (['none', 'NONE'] as $keyword) {
                yield $name.' '.$keyword => [$role, $keyword];
            }
        }
    }

    private function html(string $source, string $keyword, string $expected): string
    {
        $declaration = 'variable' === $source ? '--Mode:'.$keyword.';display:var(--Mode)' : 'display:'.$keyword;
        $style = '<style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}#target{width:100px;list-style-type:disc;list-style-position:inside}#a{width:40px;height:16px}#b{width:60px;height:16px}';
        $style .= ('inline' === $source ? '' : '#target{'.$declaration.'}').'</style>';
        $content = 'list-item' === $expected ? 'MiXeD Case' : '<div id="a">One</div><div id="b">Two</div>';

        return '<!doctype html>'.$style.'<div id="target"'.('inline' === $source ? ' style="'.$declaration.'"' : '').'>'.$content.'</div><p id="after">After</p>';
    }
}
