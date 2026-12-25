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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FontWeightAnimationTest extends TestCase
{
    #[DataProvider('computedWeights')]
    public function testWeightsUseComputedNumericEndpoints(string $css, string $html, bool $pseudo, bool $animation, array $expected)
    {
        $session = (new HtmlRenderer())->createSession('<style>'.$css.'</style>'.$html, new RenderingContext(200, 100, null, null, null, new FontStyle('monospace', 16, 16), [], 'html,body,div,p{display:block;margin:0}'));
        $target = $session->getDocument()->getElementById('p');
        $session->render();
        if (!$animation) {
            $target->setAttribute('class', 'changed');
            $session->invalidate();
        }
        $actual = [];
        $previous = 0.0;
        foreach ([0.0, .4, .6, 1.0] as $time) {
            $session->advance($time - $previous);
            $result = $session->render();
            $previous = $time;
            if ($pseudo) {
                $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && 'X' === $op['text']));
                $actual[] = (string) $texts[0]['font-weight'];
            } else {
                $actual[] = $result->getComputedStyle($target)['font-weight'];
            }
        }
        $this->assertSame($expected, $actual);
    }

    public static function computedWeights(): iterable
    {
        yield 'keywords' => ['p{font-weight:normal;transition:font-weight 1s linear}p.changed{font-weight:bold}', '<p id="p">X</p>', false, false, ['400', '520', '580', '700']];
        yield 'relative to parent' => ['div{font-weight:800}p{font-weight:normal;transition:font-weight 1s linear}p.changed{font-weight:bolder}', '<div><p id="p">X</p></div>', false, false, ['400', '600', '700', '900']];
        yield 'variable' => ['p{--w:normal;font-weight:var(--w);transition:font-weight 1s linear}p.changed{--w:bold}', '<p id="p">X</p>', false, false, ['400', '520', '580', '700']];
        yield 'pseudo parent' => ['p{font-weight:800}p::before{content:"X";font-weight:normal;transition:font-weight 1s linear}p.changed::before{font-weight:bolder}', '<p id="p"></p>', true, false, ['400', '600', '700', '900']];
        yield 'keyframe parent' => ['div{font-weight:800}@keyframes w{from{font-weight:lighter}to{font-weight:bolder}}p{font-weight:normal;animation:w 1s linear both}', '<div><p id="p">X</p></div>', false, true, ['700', '780', '820', '900']];
        yield 'pseudo keyframe parent' => ['p{font-weight:800}@keyframes w{from{font-weight:lighter}to{font-weight:bolder}}p::before{content:"X";font-weight:normal;animation:w 1s linear both}', '<p id="p"></p>', true, true, ['700', '780', '820', '900']];
        yield 'inherited keyframe' => ['div{font-weight:800}@keyframes w{from{font-weight:inherit}to{font-weight:normal}}p{font-weight:normal;animation:w 1s linear both}', '<div><p id="p">X</p></div>', false, true, ['800', '640', '560', '400']];
    }
}
