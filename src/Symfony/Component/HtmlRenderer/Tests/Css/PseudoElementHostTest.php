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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;

final class PseudoElementHostTest extends TestCase
{
    public function testUniversalPseudoElementRulesStyleOnlyTheElementsThatHaveThem()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>::-webkit-file-upload-button{font:inherit}::view-transition-new(root){animation:none}#host{overflow:auto;scroll-marker-group:after}</style><div id="plain"><input id="input"><textarea id="area"></textarea></div><div id="host"><p id="item">A</p></div>');
        $resolver = new StyleResolver();
        $resolver->resolve($document, 400, 200);

        foreach (['plain', 'host', 'item'] as $id) {
            $this->assertSame([], $resolver->getPseudoStyle($document->getElementById($id), 'placeholder'), $id);
        }
        foreach (['input', 'area'] as $id) {
            $this->assertArrayHasKey('color', $resolver->getPseudoStyle($document->getElementById($id), 'placeholder'), $id);
            $this->assertSame([], $resolver->getPseudoStyle($document->getElementById($id), '-webkit-file-upload-button'), $id);
        }
        $this->assertSame([], $resolver->getPseudoStyle($document->documentElement, 'view-transition-new'));
        $this->assertNotSame([], $resolver->getPseudoStyle($document->getElementById('host'), 'scroll-marker-group'));
        $this->assertSame([], $resolver->getPseudoStyle($document->getElementById('plain'), 'scroll-marker-group'));
        $this->assertNotSame([], $resolver->getPseudoStyle($document->getElementById('item'), 'scroll-marker'));
        $this->assertSame([], $resolver->getPseudoStyle($document->getElementById('input'), 'scroll-marker'));
    }

    public function testCustomPropertiesAreNotCopiedIntoPseudoElementsOfEveryElement()
    {
        $properties = '';
        for ($i = 0; $i < 200; ++$i) {
            $properties .= \sprintf('--p%d:%s;', $i, 0 === $i % 2 ? 'var(--p'.max(0, $i - 1).') '.$i.'px' : 'v'.$i);
        }
        $body = '';
        for ($i = 0; $i < 100; ++$i) {
            $body .= \sprintf('<div style="width:%dpx"><span>%d</span></div>', 100 + $i, $i);
        }
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>:root{'.$properties.'}::-webkit-file-upload-button{font:inherit}::view-transition-new(root){animation:none}</style>'.$body);
        $resolver = new StyleResolver();
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $resolver->resolve($document, 800, 600);

        // Each of the 200 elements inherits the 200 custom properties: 16 MiB, against 47 MiB when each also styled
        // every pseudo-element that a universal rule matches
        $this->assertLessThan(28 * 1024 * 1024, memory_get_peak_usage() - $before);
    }
}
