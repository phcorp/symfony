<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class TextTargetShadowStateTest extends TestCase
{
    #[DataProvider('scenes')]
    public function testTextTargetsKeepTheMeasuredComposedAndSourceIdentities(string $html, string $text, string $expected, string $marker, bool $connected, int $width, int $height, int $resolution)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><input id="field">'.$html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $field = $document->getElementById('field');
        $host = $document->getElementById('host');
        $session->focus($field);
        $this->assertTrue($session->navigate('#field:~:text='.$text));
        $target = $session->getTarget();
        $this->assertInstanceOf(\Dom\Element::class, $target);
        $this->assertSame($expected, $target->id);
        $this->assertSame($connected, $target->isConnected);
        $this->assertSame($field, $session->getFocusedElement());
        $this->assertSame($marker, $session->render()->getComputedStyle($target)['--target-state'] ?? '');
        $paragraph = null;
        foreach ($session->render()->getTextSources() as [$owner]) {
            if ('p' === $owner->id) {
                $paragraph = $owner;
                break;
            }
        }
        $this->assertInstanceOf(\Dom\Element::class, $paragraph);
        $this->assertSame('host' === $expected ? $host : ('p' === $expected ? $paragraph : $paragraph->querySelector('#inner')), $target);
        if (null !== $light = $document->getElementById('light')) {
            $this->assertSame($host, $light->parentElement);
        }
        $this->assertSame($target, $session->getTarget());
        $this->assertSame($source, $document->saveHtml());
    }

    public static function scenes(): iterable
    {
        foreach ([
            'simple' => ['<div id="host"><template shadowrootmode="open"><style>slot{display:contents}:target{--target-state:yes}::target-text{color:black;background-color:yellow}</style><p id="p">before <span id="inner">needle</span> after</p></template></div>', 'needle', 'inner', 'yes', false],
            'plain' => ['<div id="host">needle<template shadowrootmode="open"><style>slot{display:contents}:target{--target-state:yes}::target-text{color:black;background-color:yellow}</style><p id="p">before <slot id="slot"></slot> after</p></template></div>', 'needle', 'host', '', true],
            'cross' => ['<div id="host"><span slot="label" id="light">needle</span><template shadowrootmode="open"><style>slot{display:contents}:target{--target-state:yes}::target-text{color:black;background-color:yellow}</style><p id="p">before <slot name="label" id="slot"></slot> after</p></template></div>', 'before,needle', 'p', 'yes', false],
        ] as $name => [$html, $text, $expected, $marker, $connected]) {
            foreach (['mobile' => [390, 844], 'tablet' => [768, 1024], 'desktop' => [1440, 900]] as $viewport => [$width, $height]) {
                foreach ([1, 2] as $resolution) {
                    yield $name.' '.$viewport.' @'.$resolution => [$html, $text, $expected, $marker, $connected, $width, $height, $resolution];
                }
            }
        }
    }
}
