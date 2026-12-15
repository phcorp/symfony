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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ShadowPrecisionTest extends TestCase
{
    public function testComputedShadowLengthsRoundTripIntoPaintGeometryIndependentlyOfPhpPrecision()
    {
        $precision = \ini_get('precision');
        $locale = setlocale(\LC_NUMERIC, 0);
        try {
            ini_set('precision', '3');
            setlocale(\LC_NUMERIC, 'fr_FR.UTF-8', 'fr_FR', 'de_DE.UTF-8', 'C');
            $x = '0.12345678901234567';
            $y = '-0.23456789012345678';
            $blur = '0.34567890123456789';
            $result = new HtmlRenderer()->render('<!doctype html><style>p{box-shadow:'.$x.'px '.$y.'px '.$blur.'px -.4567890123456789px red;text-shadow:'.$x.'px '.$y.'px '.$blur.'px blue;filter:brightness(.12345678901234567) drop-shadow('.$x.'px '.$y.'px '.$blur.'px red)}</style><p>X</p>', new RenderingContext(200, 100));
            $style = $result->getComputedStyle($result->getDocument()->querySelector('p'));
            $this->assertMatchesRegularExpression('/drop-shadow\(([^ ]+)px ([^ ]+)px ([^ ]+)px /', $style['filter']);
            preg_match('/drop-shadow\(([^ ]+)px ([^ ]+)px ([^ ]+)px /', $style['filter'], $match);
            $this->assertSame((float) $x, (float) $match[1]);
            $this->assertSame((float) $y, (float) $match[2]);
            $this->assertSame((float) $blur, (float) $match[3]);
            $this->assertStringStartsWith('brightness(.12345678901234567) ', $style['filter']);
            $seen = [];
            foreach ($result->getDisplayList()->getOperations() as $op) {
                if (!\in_array($op['type'], ['box-shadow', 'text-shadow'], true)) {
                    continue;
                }
                $seen[$op['type']] = true;
                $this->assertSame((float) $x, $op['layers'][0]['x']);
                $this->assertSame((float) $y, $op['layers'][0]['y']);
                $this->assertSame((float) $blur, $op['layers'][0]['blur']);
                if ('box-shadow' === $op['type']) {
                    $this->assertSame(-.4567890123456789, $op['layers'][0]['spread']);
                }
            }
            $this->assertSame(['box-shadow' => true, 'text-shadow' => true], $seen);
            $zero = new HtmlRenderer()->render('<!doctype html><p style="filter:drop-shadow(-0px 0px red);text-shadow:-0px 0px blue;box-shadow:-0px 0px red">X</p>', new RenderingContext(200, 100));
            $style = $zero->getComputedStyle($zero->getDocument()->querySelector('p'));
            foreach (['filter', 'box-shadow', 'text-shadow'] as $property) {
                $this->assertStringNotContainsString('-0px', $style[$property]);
            }
        } finally {
            ini_set('precision', $precision);
            setlocale(\LC_NUMERIC, $locale);
        }
    }
}
