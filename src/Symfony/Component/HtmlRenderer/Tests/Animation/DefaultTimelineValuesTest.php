<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Animation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class DefaultTimelineValuesTest extends TestCase
{
    public function testOpacityAndExplicitPaletteAliasesKeepTheirPropertyTypes()
    {
        $context = new RenderingContext(400, 300, null, null, null, null, [], null, ['0' => '#000000', '1' => '#cd0000']);
        $renderer = new HtmlRenderer();
        $keyframes = $renderer->createSession('<!doctype html><style>@keyframes fade{from{opacity:0;color:0}to{opacity:1;color:1}}p{animation:fade 1s linear both}</style><p>Properties</p>', $context);
        $paragraph = $keyframes->getDocument()->querySelector('p');
        $keyframes->render();
        $keyframes->advance(.5);
        $half = $keyframes->render()->getComputedStyle($paragraph);
        $this->assertSame('0.5', $half['opacity']);
        $this->assertSame('#670000', $half['color']);

        $transition = $renderer->createSession('<!doctype html><style>p{opacity:0;color:0;transition:all 1s linear}</style><p>Properties</p>', $context);
        $paragraph = $transition->getDocument()->querySelector('p');
        $transition->render();
        $paragraph->setAttribute('style', 'opacity:1;color:1');
        $transition->render();
        $transition->advance(.5);
        $half = $transition->render()->getComputedStyle($paragraph);
        $this->assertSame('0.5', $half['opacity']);
        $this->assertSame('#670000', $half['color']);

        $standard = $renderer->render('<!doctype html><p style="color:red;color:0;opacity:.5">Properties</p>', new RenderingContext(400, 300));
        $style = $standard->getComputedStyle($standard->getDocument()->querySelector('p'));
        $this->assertSame('red', $style['color']);
        $this->assertSame('.5', $style['opacity']);
    }
}
