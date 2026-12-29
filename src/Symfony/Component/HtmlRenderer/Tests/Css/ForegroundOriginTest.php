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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class ForegroundOriginTest extends TestCase
{
    public function testEqualUserAgentAndAuthorColorsKeepTheirOriginAndFullPseudoColor()
    {
        foreach ([['', false, 'user-agent', false], ['html{color:#e5e5e5}', false, 'author', false], ['', true, 'user-agent', false], ['html{color:#e5e5e5!important}', true, 'author', true]] as [$author, $native, $origin, $important]) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p::before{content:"part";opacity:.5}'.$author.'</style><p>Target</p>');
            $root = $document->documentElement;
            $paragraph = $document->querySelector('p');
            $source = $document->saveHtml();
            $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new MonospaceTextMeasurer(), [], 'html{color:#e5e5e5}');
            $states = $native ? [[$root, ['user-agent-styles' => ['' => ['color' => '#e5e5e5']]]]] : [];
            $styles = $resolver->resolve($document, 400, 300, $states);
            $this->assertSame('#e5e5e5', $styles[$paragraph]['color']);
            $this->assertSame('#e5e5e5', $resolver->getPseudoStyle($paragraph, 'before')['color']);
            $this->assertSame('.5', $resolver->getPseudoStyle($paragraph, 'before')['opacity']);
            $declaration = $resolver->getCascadeRecord($root)['declarations']['color'];
            $this->assertSame($origin, $declaration['origin']);
            $this->assertSame($important, $declaration['important']);
            $this->assertSame($source, $document->saveHtml());
        }
    }

    public function testAnimatedForegroundRemainsExplicitEvenWhenItEqualsTheUserAgentColor()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>@keyframes same{from,to{color:#e5e5e5}}html{animation:same 1s linear both}p::before{content:"part";opacity:.5}</style><p>Target</p>');
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new MonospaceTextMeasurer(), [], 'html{color:#e5e5e5}');
        $timeline = new Timeline();
        foreach ([0.0, .5] as $time) {
            $resolver->resolve($document, 400, 300, [], $timeline, $time);
            $this->assertSame('#e5e5e5', $resolver->getPseudoStyle($document->querySelector('p'), 'before')['color']);
            $this->assertTrue($resolver->getCascadeRecord($document->documentElement)['animated']['color']);
            $this->assertContains('color', $timeline->getAppliedProperties($document->documentElement));
        }
    }
}
