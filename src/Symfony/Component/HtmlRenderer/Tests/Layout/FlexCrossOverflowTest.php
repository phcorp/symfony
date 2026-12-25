<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FlexCrossOverflowTest extends TestCase
{
    #[DataProvider('provideGeometry')]
    public function testCrossOverflowMatchesBrowserGeometry(string $direction, string $wrap, string $align, string $auto, bool $rtl, array $expected, int $viewportWidth, int $viewportHeight)
    {
        $before = 'row' === $direction ? 'top' : 'left';
        $after = 'row' === $direction ? 'bottom' : 'right';
        $margin = match ($auto) {
            'both' => 'margin-'.$before.':auto;margin-'.$after.':auto',
            'before' => 'margin-'.$before.':auto',
            'after' => 'margin-'.$after.':auto',
            default => '',
        };
        $html =
            '<!doctype html><style>html,body{margin:0}#box{display:flex;flex-direction:'
            .$direction
            .';flex-wrap:'
            .$wrap
            .';align-items:'
            .$align
            .';direction:'
            .($rtl ? 'rtl' : 'ltr')
            .';width:'
            .('row' === $direction ? 80 : 16)
            .'px;height:'
            .('row' === $direction ? 16 : 80)
            .'px}#subject{flex-shrink:0;width:'
            .('row' === $direction ? 16 : 80)
            .'px;height:'
            .('row' === $direction ? 80 : 16)
            .'px;'
            .$margin
            .'}</style><div id="box"><div id="subject"></div></div>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext($viewportWidth, $viewportHeight));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        $bounds = $result->getBounds($document->getElementById('subject'))[0];
        $this->assertSame($expected, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        $style = $result->getComputedStyle($document->getElementById('box'));
        $this->assertSame([$align, $wrap], [$style['align-items'], $style['flex-wrap']]);
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideGeometry(): iterable
    {
        foreach ([[390, 844], [768, 1024], [1440, 900]] as [$width, $height]) {
            foreach (self::cases() as $name => $case) {
                yield $name.' '.$width.'x'.$height => [...$case, $width, $height];
            }
        }
    }

    #[DataProvider('provideConstrainedGeometry')]
    public function testCrossOverflowRespectsSizeAndFractionalConstraints(string $html, array $expected)
    {
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(390, 844));
        $bounds = $session->render()->getBounds($session->getDocument()->getElementById('subject'))[0];
        $this->assertSame($expected, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
    }

    public static function provideConstrainedGeometry(): iterable
    {
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:center;direction:ltr;width:80px;height:17px}#subject{flex-shrink:0;width:16px;height:80px}</style><main><div id="subject"></div></main>', [0.0, -31.5, 16.0, 80.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:center;direction:rtl;width:80px;height:17px}#subject{flex-shrink:0;width:16px;height:80px}</style><main><div id="subject"></div></main>', [64.0, -31.5, 16.0, 80.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:flex-end;direction:ltr;width:80px;height:17px}#subject{flex-shrink:0;width:16px;height:80px}</style><main><div id="subject"></div></main>', [0.0, -63.0, 16.0, 80.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:flex-end;direction:rtl;width:80px;height:17px}#subject{flex-shrink:0;width:16px;height:80px}</style><main><div id="subject"></div></main>', [64.0, -63.0, 16.0, 80.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:center;direction:ltr;width:17px;height:80px}#subject{flex-shrink:0;width:80px;height:16px}</style><main><div id="subject"></div></main>', [-31.5, 0.0, 80.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:center;direction:rtl;width:17px;height:80px}#subject{flex-shrink:0;width:80px;height:16px}</style><main><div id="subject"></div></main>', [-31.5, 0.0, 80.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:flex-end;direction:ltr;width:17px;height:80px}#subject{flex-shrink:0;width:80px;height:16px}</style><main><div id="subject"></div></main>', [-63.0, 0.0, 80.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:flex-end;direction:rtl;width:17px;height:80px}#subject{flex-shrink:0;width:80px;height:16px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 80.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;min-height:40px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 16.0, 40.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;max-height:8px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 16.0, 8.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;border:12px solid}</style><main><div id="subject"></div></main>', [0.0, 0.0, 40.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;padding:12px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 40.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;padding:8px;border:4px solid}</style><main><div id="subject"></div></main>', [0.0, 0.0, 40.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;min-height:40px;max-height:8px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 16.0, 40.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;max-height:50%}</style><main><div id="subject"></div></main>', [0.0, 0.0, 16.0, 8.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;min-height:150%}</style><main><div id="subject"></div></main>', [0.0, 0.0, 16.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;min-height:40px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 16.0, 40.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;max-height:8px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 16.0, 8.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;border:12px solid}</style><main><div id="subject"></div></main>', [0.0, 0.0, 24.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;padding:12px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 24.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;padding:8px;border:4px solid}</style><main><div id="subject"></div></main>', [0.0, 0.0, 24.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;min-height:40px;max-height:8px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 16.0, 40.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;max-height:50%}</style><main><div id="subject"></div></main>', [0.0, 0.0, 16.0, 8.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:ltr;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;min-height:150%}</style><main><div id="subject"></div></main>', [0.0, 0.0, 16.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;min-height:40px}</style><main><div id="subject"></div></main>', [64.0, 0.0, 16.0, 40.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;max-height:8px}</style><main><div id="subject"></div></main>', [64.0, 0.0, 16.0, 8.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;border:12px solid}</style><main><div id="subject"></div></main>', [40.0, 0.0, 40.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;padding:12px}</style><main><div id="subject"></div></main>', [40.0, 0.0, 40.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;padding:8px;border:4px solid}</style><main><div id="subject"></div></main>', [40.0, 0.0, 40.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;min-height:40px;max-height:8px}</style><main><div id="subject"></div></main>', [64.0, 0.0, 16.0, 40.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;max-height:50%}</style><main><div id="subject"></div></main>', [64.0, 0.0, 16.0, 8.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:content-box;min-height:150%}</style><main><div id="subject"></div></main>', [64.0, 0.0, 16.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;min-height:40px}</style><main><div id="subject"></div></main>', [64.0, 0.0, 16.0, 40.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;max-height:8px}</style><main><div id="subject"></div></main>', [64.0, 0.0, 16.0, 8.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;border:12px solid}</style><main><div id="subject"></div></main>', [56.0, 0.0, 24.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;padding:12px}</style><main><div id="subject"></div></main>', [56.0, 0.0, 24.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;padding:8px;border:4px solid}</style><main><div id="subject"></div></main>', [56.0, 0.0, 24.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;min-height:40px;max-height:8px}</style><main><div id="subject"></div></main>', [64.0, 0.0, 16.0, 40.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;max-height:50%}</style><main><div id="subject"></div></main>', [64.0, 0.0, 16.0, 8.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:row;align-items:stretch;direction:rtl;width:80px;height:16px}#subject{flex-shrink:0;width:16px;box-sizing:border-box;min-height:150%}</style><main><div id="subject"></div></main>', [64.0, 0.0, 16.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;min-width:40px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 40.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;max-width:8px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 8.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;border:12px solid}</style><main><div id="subject"></div></main>', [0.0, 0.0, 24.0, 40.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;padding:12px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 24.0, 40.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;padding:8px;border:4px solid}</style><main><div id="subject"></div></main>', [0.0, 0.0, 24.0, 40.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;min-width:40px;max-width:8px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 40.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;max-width:50%}</style><main><div id="subject"></div></main>', [0.0, 0.0, 8.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;min-width:150%}</style><main><div id="subject"></div></main>', [0.0, 0.0, 24.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;min-width:40px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 40.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;max-width:8px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 8.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;border:12px solid}</style><main><div id="subject"></div></main>', [0.0, 0.0, 24.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;padding:12px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 24.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;padding:8px;border:4px solid}</style><main><div id="subject"></div></main>', [0.0, 0.0, 24.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;min-width:40px;max-width:8px}</style><main><div id="subject"></div></main>', [0.0, 0.0, 40.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;max-width:50%}</style><main><div id="subject"></div></main>', [0.0, 0.0, 8.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:ltr;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;min-width:150%}</style><main><div id="subject"></div></main>', [0.0, 0.0, 24.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;min-width:40px}</style><main><div id="subject"></div></main>', [-24.0, 0.0, 40.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;max-width:8px}</style><main><div id="subject"></div></main>', [8.0, 0.0, 8.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;border:12px solid}</style><main><div id="subject"></div></main>', [-8.0, 0.0, 24.0, 40.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;padding:12px}</style><main><div id="subject"></div></main>', [-8.0, 0.0, 24.0, 40.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;padding:8px;border:4px solid}</style><main><div id="subject"></div></main>', [-8.0, 0.0, 24.0, 40.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;min-width:40px;max-width:8px}</style><main><div id="subject"></div></main>', [-24.0, 0.0, 40.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;max-width:50%}</style><main><div id="subject"></div></main>', [8.0, 0.0, 8.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:content-box;min-width:150%}</style><main><div id="subject"></div></main>', [-8.0, 0.0, 24.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;min-width:40px}</style><main><div id="subject"></div></main>', [-24.0, 0.0, 40.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;max-width:8px}</style><main><div id="subject"></div></main>', [8.0, 0.0, 8.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;border:12px solid}</style><main><div id="subject"></div></main>', [-8.0, 0.0, 24.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;padding:12px}</style><main><div id="subject"></div></main>', [-8.0, 0.0, 24.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;padding:8px;border:4px solid}</style><main><div id="subject"></div></main>', [-8.0, 0.0, 24.0, 24.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;min-width:40px;max-width:8px}</style><main><div id="subject"></div></main>', [-24.0, 0.0, 40.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;max-width:50%}</style><main><div id="subject"></div></main>', [8.0, 0.0, 8.0, 16.0]];
        yield ['<!doctype html><style>html,body{margin:0}main{display:flex;flex-direction:column;align-items:stretch;direction:rtl;width:16px;height:80px}#subject{flex-shrink:0;height:16px;box-sizing:border-box;min-width:150%}</style><main><div id="subject"></div></main>', [-8.0, 0.0, 24.0, 16.0]];
    }

    private static function cases(): iterable
    {
        yield 'row nowrap center none ltr' => ['row', 'nowrap', 'center', 'none', false, [0.0, -32.0, 16.0, 80.0]];
        yield 'row nowrap center none rtl' => ['row', 'nowrap', 'center', 'none', true, [64.0, -32.0, 16.0, 80.0]];
        yield 'row nowrap center both ltr' => ['row', 'nowrap', 'center', 'both', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap center both rtl' => ['row', 'nowrap', 'center', 'both', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap center before ltr' => ['row', 'nowrap', 'center', 'before', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap center before rtl' => ['row', 'nowrap', 'center', 'before', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap center after ltr' => ['row', 'nowrap', 'center', 'after', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap center after rtl' => ['row', 'nowrap', 'center', 'after', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap flex-end none ltr' => ['row', 'nowrap', 'flex-end', 'none', false, [0.0, -64.0, 16.0, 80.0]];
        yield 'row nowrap flex-end none rtl' => ['row', 'nowrap', 'flex-end', 'none', true, [64.0, -64.0, 16.0, 80.0]];
        yield 'row nowrap flex-end both ltr' => ['row', 'nowrap', 'flex-end', 'both', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap flex-end both rtl' => ['row', 'nowrap', 'flex-end', 'both', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap flex-end before ltr' => ['row', 'nowrap', 'flex-end', 'before', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap flex-end before rtl' => ['row', 'nowrap', 'flex-end', 'before', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap flex-end after ltr' => ['row', 'nowrap', 'flex-end', 'after', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap flex-end after rtl' => ['row', 'nowrap', 'flex-end', 'after', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap flex-start none ltr' => ['row', 'nowrap', 'flex-start', 'none', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap flex-start none rtl' => ['row', 'nowrap', 'flex-start', 'none', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap flex-start both ltr' => ['row', 'nowrap', 'flex-start', 'both', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap flex-start both rtl' => ['row', 'nowrap', 'flex-start', 'both', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap flex-start before ltr' => ['row', 'nowrap', 'flex-start', 'before', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap flex-start before rtl' => ['row', 'nowrap', 'flex-start', 'before', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap flex-start after ltr' => ['row', 'nowrap', 'flex-start', 'after', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row nowrap flex-start after rtl' => ['row', 'nowrap', 'flex-start', 'after', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row wrap center none ltr' => ['row', 'wrap', 'center', 'none', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row wrap center none rtl' => ['row', 'wrap', 'center', 'none', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row wrap center both ltr' => ['row', 'wrap', 'center', 'both', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row wrap center both rtl' => ['row', 'wrap', 'center', 'both', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row wrap center before ltr' => ['row', 'wrap', 'center', 'before', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row wrap center before rtl' => ['row', 'wrap', 'center', 'before', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row wrap center after ltr' => ['row', 'wrap', 'center', 'after', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row wrap center after rtl' => ['row', 'wrap', 'center', 'after', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-end none ltr' => ['row', 'wrap', 'flex-end', 'none', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-end none rtl' => ['row', 'wrap', 'flex-end', 'none', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-end both ltr' => ['row', 'wrap', 'flex-end', 'both', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-end both rtl' => ['row', 'wrap', 'flex-end', 'both', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-end before ltr' => ['row', 'wrap', 'flex-end', 'before', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-end before rtl' => ['row', 'wrap', 'flex-end', 'before', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-end after ltr' => ['row', 'wrap', 'flex-end', 'after', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-end after rtl' => ['row', 'wrap', 'flex-end', 'after', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-start none ltr' => ['row', 'wrap', 'flex-start', 'none', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-start none rtl' => ['row', 'wrap', 'flex-start', 'none', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-start both ltr' => ['row', 'wrap', 'flex-start', 'both', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-start both rtl' => ['row', 'wrap', 'flex-start', 'both', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-start before ltr' => ['row', 'wrap', 'flex-start', 'before', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-start before rtl' => ['row', 'wrap', 'flex-start', 'before', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-start after ltr' => ['row', 'wrap', 'flex-start', 'after', false, [0.0, 0.0, 16.0, 80.0]];
        yield 'row wrap flex-start after rtl' => ['row', 'wrap', 'flex-start', 'after', true, [64.0, 0.0, 16.0, 80.0]];
        yield 'row wrap-reverse center none ltr' => ['row', 'wrap-reverse', 'center', 'none', false, [0.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse center none rtl' => ['row', 'wrap-reverse', 'center', 'none', true, [64.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse center both ltr' => ['row', 'wrap-reverse', 'center', 'both', false, [0.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse center both rtl' => ['row', 'wrap-reverse', 'center', 'both', true, [64.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse center before ltr' => ['row', 'wrap-reverse', 'center', 'before', false, [0.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse center before rtl' => ['row', 'wrap-reverse', 'center', 'before', true, [64.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse center after ltr' => ['row', 'wrap-reverse', 'center', 'after', false, [0.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse center after rtl' => ['row', 'wrap-reverse', 'center', 'after', true, [64.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-end none ltr' => ['row', 'wrap-reverse', 'flex-end', 'none', false, [0.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-end none rtl' => ['row', 'wrap-reverse', 'flex-end', 'none', true, [64.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-end both ltr' => ['row', 'wrap-reverse', 'flex-end', 'both', false, [0.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-end both rtl' => ['row', 'wrap-reverse', 'flex-end', 'both', true, [64.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-end before ltr' => ['row', 'wrap-reverse', 'flex-end', 'before', false, [0.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-end before rtl' => ['row', 'wrap-reverse', 'flex-end', 'before', true, [64.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-end after ltr' => ['row', 'wrap-reverse', 'flex-end', 'after', false, [0.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-end after rtl' => ['row', 'wrap-reverse', 'flex-end', 'after', true, [64.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-start none ltr' => ['row', 'wrap-reverse', 'flex-start', 'none', false, [0.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-start none rtl' => ['row', 'wrap-reverse', 'flex-start', 'none', true, [64.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-start both ltr' => ['row', 'wrap-reverse', 'flex-start', 'both', false, [0.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-start both rtl' => ['row', 'wrap-reverse', 'flex-start', 'both', true, [64.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-start before ltr' => ['row', 'wrap-reverse', 'flex-start', 'before', false, [0.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-start before rtl' => ['row', 'wrap-reverse', 'flex-start', 'before', true, [64.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-start after ltr' => ['row', 'wrap-reverse', 'flex-start', 'after', false, [0.0, -64.0, 16.0, 80.0]];
        yield 'row wrap-reverse flex-start after rtl' => ['row', 'wrap-reverse', 'flex-start', 'after', true, [64.0, -64.0, 16.0, 80.0]];
        yield 'column nowrap center none ltr' => ['column', 'nowrap', 'center', 'none', false, [-32.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap center none rtl' => ['column', 'nowrap', 'center', 'none', true, [-32.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap center both ltr' => ['column', 'nowrap', 'center', 'both', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap center both rtl' => ['column', 'nowrap', 'center', 'both', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap center before ltr' => ['column', 'nowrap', 'center', 'before', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap center before rtl' => ['column', 'nowrap', 'center', 'before', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap center after ltr' => ['column', 'nowrap', 'center', 'after', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap center after rtl' => ['column', 'nowrap', 'center', 'after', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-end none ltr' => ['column', 'nowrap', 'flex-end', 'none', false, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-end none rtl' => ['column', 'nowrap', 'flex-end', 'none', true, [0.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-end both ltr' => ['column', 'nowrap', 'flex-end', 'both', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-end both rtl' => ['column', 'nowrap', 'flex-end', 'both', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-end before ltr' => ['column', 'nowrap', 'flex-end', 'before', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-end before rtl' => ['column', 'nowrap', 'flex-end', 'before', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-end after ltr' => ['column', 'nowrap', 'flex-end', 'after', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-end after rtl' => ['column', 'nowrap', 'flex-end', 'after', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-start none ltr' => ['column', 'nowrap', 'flex-start', 'none', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-start none rtl' => ['column', 'nowrap', 'flex-start', 'none', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-start both ltr' => ['column', 'nowrap', 'flex-start', 'both', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-start both rtl' => ['column', 'nowrap', 'flex-start', 'both', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-start before ltr' => ['column', 'nowrap', 'flex-start', 'before', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-start before rtl' => ['column', 'nowrap', 'flex-start', 'before', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-start after ltr' => ['column', 'nowrap', 'flex-start', 'after', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column nowrap flex-start after rtl' => ['column', 'nowrap', 'flex-start', 'after', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap center none ltr' => ['column', 'wrap', 'center', 'none', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap center none rtl' => ['column', 'wrap', 'center', 'none', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap center both ltr' => ['column', 'wrap', 'center', 'both', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap center both rtl' => ['column', 'wrap', 'center', 'both', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap center before ltr' => ['column', 'wrap', 'center', 'before', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap center before rtl' => ['column', 'wrap', 'center', 'before', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap center after ltr' => ['column', 'wrap', 'center', 'after', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap center after rtl' => ['column', 'wrap', 'center', 'after', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-end none ltr' => ['column', 'wrap', 'flex-end', 'none', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-end none rtl' => ['column', 'wrap', 'flex-end', 'none', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-end both ltr' => ['column', 'wrap', 'flex-end', 'both', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-end both rtl' => ['column', 'wrap', 'flex-end', 'both', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-end before ltr' => ['column', 'wrap', 'flex-end', 'before', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-end before rtl' => ['column', 'wrap', 'flex-end', 'before', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-end after ltr' => ['column', 'wrap', 'flex-end', 'after', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-end after rtl' => ['column', 'wrap', 'flex-end', 'after', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-start none ltr' => ['column', 'wrap', 'flex-start', 'none', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-start none rtl' => ['column', 'wrap', 'flex-start', 'none', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-start both ltr' => ['column', 'wrap', 'flex-start', 'both', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-start both rtl' => ['column', 'wrap', 'flex-start', 'both', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-start before ltr' => ['column', 'wrap', 'flex-start', 'before', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-start before rtl' => ['column', 'wrap', 'flex-start', 'before', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-start after ltr' => ['column', 'wrap', 'flex-start', 'after', false, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap flex-start after rtl' => ['column', 'wrap', 'flex-start', 'after', true, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse center none ltr' => ['column', 'wrap-reverse', 'center', 'none', false, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse center none rtl' => ['column', 'wrap-reverse', 'center', 'none', true, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse center both ltr' => ['column', 'wrap-reverse', 'center', 'both', false, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse center both rtl' => ['column', 'wrap-reverse', 'center', 'both', true, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse center before ltr' => ['column', 'wrap-reverse', 'center', 'before', false, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse center before rtl' => ['column', 'wrap-reverse', 'center', 'before', true, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse center after ltr' => ['column', 'wrap-reverse', 'center', 'after', false, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse center after rtl' => ['column', 'wrap-reverse', 'center', 'after', true, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-end none ltr' => ['column', 'wrap-reverse', 'flex-end', 'none', false, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-end none rtl' => ['column', 'wrap-reverse', 'flex-end', 'none', true, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-end both ltr' => ['column', 'wrap-reverse', 'flex-end', 'both', false, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-end both rtl' => ['column', 'wrap-reverse', 'flex-end', 'both', true, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-end before ltr' => ['column', 'wrap-reverse', 'flex-end', 'before', false, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-end before rtl' => ['column', 'wrap-reverse', 'flex-end', 'before', true, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-end after ltr' => ['column', 'wrap-reverse', 'flex-end', 'after', false, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-end after rtl' => ['column', 'wrap-reverse', 'flex-end', 'after', true, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-start none ltr' => ['column', 'wrap-reverse', 'flex-start', 'none', false, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-start none rtl' => ['column', 'wrap-reverse', 'flex-start', 'none', true, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-start both ltr' => ['column', 'wrap-reverse', 'flex-start', 'both', false, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-start both rtl' => ['column', 'wrap-reverse', 'flex-start', 'both', true, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-start before ltr' => ['column', 'wrap-reverse', 'flex-start', 'before', false, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-start before rtl' => ['column', 'wrap-reverse', 'flex-start', 'before', true, [0.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-start after ltr' => ['column', 'wrap-reverse', 'flex-start', 'after', false, [-64.0, 0.0, 80.0, 16.0]];
        yield 'column wrap-reverse flex-start after rtl' => ['column', 'wrap-reverse', 'flex-start', 'after', true, [0.0, 0.0, 80.0, 16.0]];
    }
}
