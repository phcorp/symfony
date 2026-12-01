<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;

final class ReducedMotionInvalidationTest extends TestCase
{
    public function testChangedPreferenceInvalidatesCachedDescendantsAndSameValueDoesNothing()
    {
        $child = new class extends AbstractWidget {
            public array $observed = [];

            public function render(RenderContext $context): array
            {
                $reduced = $this->getContext()->prefersReducedMotion();
                $this->observed[] = $reduced;

                return [$reduced ? 'Still' : 'Move'];
            }
        };
        $inner = new ContainerWidget();
        $inner->add($child);
        $outer = new ContainerWidget();
        $outer->add($inner);
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $tui->add($outer);
        try {
            $tui->start();
            $tui->processRender();
            self::assertSame([false], $child->observed);
            $revision = $child->getRenderRevision();
            $tui->setReducedMotion(false);
            $tui->processRender();
            self::assertSame($revision, $child->getRenderRevision());
            self::assertSame([false], $child->observed);
            $tui->setReducedMotion(true);
            $tui->processRender();
            self::assertSame([false, true], $child->observed);
            $tui->setReducedMotion(true);
            $tui->requestRender();
            $tui->processRender();
            self::assertSame([false, true], $child->observed);
            $tui->setReducedMotion(false);
            $tui->processRender();
            self::assertSame([false, true, false], $child->observed);
        } finally {
            $tui->stop();
        }
    }
}
