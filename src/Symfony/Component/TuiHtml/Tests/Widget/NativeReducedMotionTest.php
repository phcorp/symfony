<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Widget;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NativeReducedMotionTest extends TestCase
{
    public function testInitialApplicationPreferenceReachesTheDocument()
    {
        $this->assertPreference(true, false, null, null, 'reduce');
    }

    public function testChangedApplicationPreferenceReachesACachedNestedDocument()
    {
        $this->assertPreference(false, true, null, null, 'reduce');
    }

    public function testExplicitDocumentMediaTakesPriorityOverTheApplication()
    {
        $this->assertPreference(true, false, new MediaContext(), null, 'no-preference');
    }

    public function testExplicitCoreMediaTakesPriorityOverTheApplication()
    {
        $this->assertPreference(true, false, null, new RenderingContext(160, 80, null, null, null, null, ['prefers-reduced-motion' => 'no-preference']), 'no-preference');
    }

    public function testClearingApplicationPreferenceReachesACachedNestedDocument()
    {
        $this->assertPreference(true, true, null, null, 'no-preference');
    }

    public function testRepeatedMountAndSizeChangesKeepTheApplicationPreference()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 5));
        $tui->setReducedMotion();
        $view = new HtmlBuilder()->build('<p>a</p>');
        $view->mount($tui);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            self::assertTrue($tui->prefersReducedMotion());
            $view->getRoot()->setMediaContext(new MediaContext()->withReducedMotion()->withSize(60, 10));
            $tui->processRender();
            self::assertTrue($tui->prefersReducedMotion());
            self::assertSame('reduce', $view->getSession()->getContext()->mediaFeatures['prefers-reduced-motion']);
            self::assertSame(320.0, $view->getSession()->getContext()->width);
            self::assertSame(80.0, $view->getSession()->getContext()->height);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    private function assertPreference(bool $initial, bool $change, ?MediaContext $media, ?RenderingContext $context, string $expected): void
    {
        $view = new HtmlBuilder($context)->build('<style>p{margin:0;color:blue}@media(prefers-reduced-motion:reduce){p{color:red}}</style><p id="p">A</p>');
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $outer = new ContainerWidget();
        $tui->add($outer);
        $view->mount($tui, $outer);
        $view->getRoot()->setMediaContext($media);
        $tui->setReducedMotion($initial);
        try {
            $tui->start();
            $tui->processRender();
            if ($change) {
                $tui->setReducedMotion(!$initial);
                $tui->processRender();
            }
            self::assertSame($expected, $view->getSession()->getContext()->mediaFeatures['prefers-reduced-motion']);
            self::assertSame('reduce' === $expected ? 'red' : 'blue', $view->getSession()->render()->getComputedStyle($view->getById('p'))['color']);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
