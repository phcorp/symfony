<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class PreparedTimelineSessionTest extends TestCase
{
    private const CSS = '@keyframes fade{from{color:red;width:1ch}to{color:blue;width:3ch}}p{animation:fade 1s linear infinite}p.hot{font-weight:700}p:hover{font-style:italic}';

    public function testPreparedTimelineMatchesFullPreparationAcrossTicksAndMutations()
    {
        $views = $terminals = $apps = [];
        for ($index = 0; $index < 2; ++$index) {
            $view = (new HtmlBuilder())->build('<style>'.self::CSS.'</style><p id="target"><span>Child</span></p>');
            $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, Density::Regular, false, false, false, null, false, MediaContext::TRUE_COLORS, false));
            $terminal = new VirtualTerminal(80, 24);
            $app = new Tui(null, $terminal);
            $view->mount($app);
            $app->start();
            $views[] = $view;
            $terminals[] = $terminal;
            $apps[] = $app;
        }
        try {
            $previous = 0.;
            $prepared = null;
            $full = null;
            foreach ([0., .25, .5, .75] as $step => $time) {
                $views[0]->getById('target')->className = 'full-'.$step;
                foreach ($views as $index => $view) {
                    $view->getSession()->advance($time - $previous);
                    $terminals[$index]->clearOutput();
                    $apps[$index]->processRender();
                    $this->assertTrue($view->getSession()->getContext()->stableMeasurements);
                    $this->assertTrue($view->getSession()->isAnimating());
                }
                $this->assertSame(self::snapshot($views[0]), self::snapshot($views[1]));
                $this->assertSame($terminals[0]->getOutput(), $terminals[1]->getOutput());
                $stage = self::stage($views[1]);
                $fullStage = self::stage($views[0]);
                if (0 === $step) {
                    $this->assertNull($stage);
                    $this->assertNull($fullStage);
                } else {
                    if ($step >= 2) {
                        $this->assertNotNull($stage);
                    }
                    if (null !== $prepared) {
                        $this->assertSame($prepared, $stage);
                        $this->assertNotSame($full, $fullStage);
                    }
                    $prepared = $stage;
                }
                $full = $fullStage;
                $previous = $time;
            }
            foreach ($views as $view) {
                $target = $view->getById('target');
                $target->className .= ' hot';
                $bounds = $view->getSession()->render()->getBounds($target)[0];
                $view->getSession()->handlePointerAt($bounds->x + .5, $bounds->y + .5);
                $view->getSession()->advance(.125);
            }
            foreach ($apps as $app) {
                $app->processRender();
            }
            $this->assertSame(self::snapshot($views[0]), self::snapshot($views[1]));
            $this->assertSame('700', $views[1]->getSession()->render()->getComputedStyle($views[1]->getById('target'))['font-weight']);
            $this->assertSame('italic', $views[1]->getSession()->render()->getComputedStyle($views[1]->getById('target'))['font-style']);
            foreach (['rules', 'ua', 'device'] as $change) {
                foreach ($views as $index => $view) {
                    if ('rules' === $change) {
                        $view->getDocument()->querySelector('style')->textContent .= 'p{padding:1ch;background-color:#123456}';
                    } elseif ('ua' === $change) {
                        $view->getSession()->setUserAgentStyle($view->getById('target'), ['border' => '1px solid green']);
                    } else {
                        $terminals[$index]->simulateResize(100, 40);
                    }
                    $view->getSession()->advance(.03125);
                    $terminals[$index]->clearOutput();
                    $apps[$index]->processRender();
                }
                $this->assertSame(self::snapshot($views[0]), self::snapshot($views[1]), $change);
                $this->assertSame($terminals[0]->getOutput(), $terminals[1]->getOutput(), $change);
            }
        } finally {
            foreach ($views as $index => $view) {
                $view->unmount();
                $apps[$index]->stop();
            }
        }
    }

    private static function resolver(HtmlView $view): StyleResolver
    {
        return (new \ReflectionProperty($view->getSession(), 'resolver'))->getValue($view->getSession());
    }

    private static function stage(HtmlView $view): mixed
    {
        return (new \ReflectionProperty(self::resolver($view), 'preparedCascade'))->getValue(self::resolver($view));
    }

    private static function snapshot(HtmlView $view): array
    {
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $owner = $view->getById('target');
        $result = $view->getSession()->render();
        $styles = $records = $bounds = [];
        foreach ($document->querySelectorAll('*') as $element) {
            $styles[] = $result->getComputedStyle($element);
            $records[] = self::resolver($view)->getCascadeRecord($element);
            $bounds[] = \array_map(static fn ($rect): array => [$rect->x, $rect->y, $rect->width, $rect->height], $result->getBounds($element));
        }
        self::assertSame($source, $document->saveHtml());
        self::assertSame($owner, $view->getById('target'));

        return [$styles, $records, $bounds, $result->getDisplayList()->getOperations()];
    }
}
