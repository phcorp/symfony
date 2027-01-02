<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Resource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Html\ShadowRoots;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingFrame;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class ShadowBaseTest extends TestCase
{
    #[DataProvider('provideShadowBases')]
    public function testResourceOriginsUseTheSemanticDocument(string $light, string $shadow, string $prefix)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><x-card>'.$light.'<template shadowrootmode="open">'.$shadow.'<div style="width:8px;height:8px;background-image:url(icon.svg)">Inside</div><img src="icon.svg"></template></x-card>');
        $before = $document->saveHtml();
        $view = (new ShadowRoots())->createView($document);
        $visual = $view['document']->querySelector('div');
        $owner = $view['owners'][$visual];
        $reads = [];
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><rect width="8" height="8" fill="blue"/></svg>';
        $context = new RenderingContext(100, 100, null, new ResourceLoader(static function (string $url) use (&$reads, $prefix, $svg): ?string {
            $reads[] = $url;

            return $prefix.'icon.svg' === $url ? $svg : null;
        }));
        $result = (new RenderingFrame())->compute($document, $context, [], null, 0, null, null, null, $view);
        $this->assertSame('' === $prefix ? 'url(icon.svg)' : 'url("'.$prefix.'icon.svg")', $result->getComputedStyle($owner)['background-image']);
        $this->assertSame([$prefix.'icon.svg'], array_values(array_unique($reads)));
        $this->assertContains('svg', array_column($result->getDisplayList()->getOperations(), 'type'));
        $this->assertSame($before, $document->saveHtml());
        $this->assertSame($owner, $view['owners'][$visual]);
    }

    public function testStylesheetOriginsAndPreparedCascadeUseOriginalOwners()
    {
        $document = \Dom\HTMLDocument::createFromString(
            '<!doctype html><x-card><base href="https://light.test/"><template shadowrootmode="open">'
            .'<base href="https://shadow.test/"><link rel="stylesheet" href="sheet/app.css">'
            .'<style>div::before{content:"Before";background-image:url(pseudo.svg)}</style>'
            .'<div style="background-image:url(inline.svg)">Inside</div><div id="sheet">Sheet</div></template>'
            .'</x-card>',
        );
        $before = $document->saveHtml();
        $view = (new ShadowRoots())->createView($document);
        $visual = $view['document']->querySelector('div');
        $reads = [];
        $resources = new \Symfony\Component\HtmlRenderer\Resource\ResourceCollection(new ResourceLoader(static function (string $url) use (&$reads): ?string {
            $reads[] = $url;

            return 'https://light.test/sheet/app.css' === $url ? 'div{color:lime;background-image:url(sheet.svg)}' : null;
        }));
        $resolver = new \Symfony\Component\HtmlRenderer\Css\StyleResolver($resources);
        $styles = $resolver->resolve($view['document'], 100, 100, [], null, 0, null, null, $view['owners'], $view['depths'], null, true);
        $this->assertSame(['https://light.test/sheet/app.css'], $reads);
        $this->assertSame('lime', $styles[$visual]['color']);
        $this->assertSame('url("https://light.test/sheet/sheet.svg")', $styles[$visual->nextElementSibling]['background-image']);
        $this->assertSame('url("https://light.test/inline.svg")', $styles[$visual]['background-image']);
        $pseudo = $resolver->getPseudoStyle($visual, 'before');
        $this->assertSame('url("https://light.test/pseudo.svg")', $pseudo['background-image']);
        $prepared = $resolver->resolvePrepared(new \Symfony\Component\HtmlRenderer\Animation\Timeline(), 1);
        $this->assertSame($styles[$visual], $prepared[$visual]);
        $this->assertSame($pseudo, $resolver->getPseudoStyle($visual, 'before'));
        $this->assertSame(['https://light.test/sheet/app.css'], $reads);
        $this->assertSame($before, $document->saveHtml());
    }

    public static function provideShadowBases(): iterable
    {
        yield 'shadow-only' => ['', '<base href="https://shadow.test/">', ''];
        yield 'unassigned-light' => ['<base href="https://light.test/">', '', 'https://light.test/'];
    }
}
