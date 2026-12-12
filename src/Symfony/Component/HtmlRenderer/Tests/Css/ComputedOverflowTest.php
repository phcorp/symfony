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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ComputedOverflowTest extends TestCase
{
    #[DataProvider('provideAxes')]
    public function testAxesComputeTogether(string $declarations, string $x, string $y)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><div style="'.$declarations.'"></div>', new RenderingContext(100, 100));
        $element = $session->getDocument()->querySelector('div');
        $style = $session->render()->getComputedStyle($element);
        self::assertSame($x, $style['overflow-x'] ?? 'visible');
        self::assertSame($y, $style['overflow-y'] ?? 'visible');
    }

    public static function provideAxes(): iterable
    {
        $cases = json_decode(file_get_contents(__DIR__.'/../Fixtures/computed-overflow-chrome.json'), true, 512, \JSON_THROW_ON_ERROR)['cases'];
        foreach ($cases as $case) {
            yield $case['declarations'] => [$case['declarations'], ...$case['expected']];
        }
    }

    public function testPseudoAndMutationUseTheSameComputedClipping()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}#clip{width:40px;height:16px;overflow-x:hidden}span{display:block;position:relative;top:32px;width:10px;height:16px}#clip::before{content:"P";display:block;height:16px;overflow-x:hidden}</style><div id="clip"><span id="child">X</span></div>', new RenderingContext(100, 100));
        $clip = $session->getDocument()->getElementById('clip');
        $child = $session->getDocument()->getElementById('child');
        $source = $session->getDocument()->saveHtml();
        $before = $session->render();
        self::assertSame('auto', $before->getComputedStyle($clip)['overflow-y']);
        $resolver = new StyleResolver();
        $resolver->resolve($session->getDocument(), 100, 100);
        self::assertSame('auto', $resolver->getPseudoStyle($clip, 'before')['overflow-y']);
        self::assertSame(48.0, $before->getBounds($child)[0]->y);
        self::assertNotSame($child, $before->hitTest(4, 52));
        self::assertSame($source, $session->getDocument()->saveHtml());
        $clip->setAttribute('style', 'overflow-x:clip');
        $after = $session->render();
        self::assertNotSame($before, $after);
        self::assertSame($child, $session->getDocument()->getElementById('child'));
        self::assertSame('visible', $after->getComputedStyle($clip)['overflow-y'] ?? 'visible');
        self::assertSame($child, $after->hitTest(4, 52));
    }
}
