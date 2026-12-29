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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;

final class RetainedButtonInputTest extends TestCase
{
    use DensitiesTrait;

    #[DataProvider('densities')]
    public function testPhysicalEnterAndSpaceActivateTheSameSourceButton(Density $density)
    {
        $view = (new HtmlBuilder())->build('<button>Save</button>');
        $widget = $view->getRoot();
        $widget->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $widget->render(new RenderContext(40, 1));
        $widget->setFocused(true);
        $button = $view->querySelector('button');
        $view->getSession()->focus($button, true);
        $this->assertSame($button, $view->getSession()->getFocusedElement());
        $targets = [];
        $view->getSession()->on('click', static function ($event) use (&$targets): void { $targets[] = $event->target; });
        $widget->handleInput("\r");
        $widget->handleInput(' ');
        $widget->handleInput('x');
        $this->assertSame([$button, $button], $targets);
        $this->assertSame($button, $view->getSession()->getFocusedElement());
    }

    #[DataProvider('disabledProfiles')]
    public function testDisabledButtonsCannotBeActivatedByPhysicalOrSemanticInput(Density $density, bool $physical)
    {
        $view = (new HtmlBuilder())->build('<button disabled>Save</button>');
        $widget = $view->getRoot();
        $widget->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $widget->render(new RenderContext(40, 1));
        $widget->setFocused(true);
        $targets = [];
        $view->getSession()->on('click', static function ($event) use (&$targets): void { $targets[] = $event->target; });
        $button = $view->querySelector('button');
        if ($physical) {
            $widget->handleInput("\r");
        } else {
            $view->getSession()->activate($button);
        }
        $this->assertSame([], $targets);
        $this->assertNull($view->getSession()->getFocusedElement());
    }

    #[DataProvider('densities')]
    public function testTheNativeInputHookPrecedesDocumentButtonActivation(Density $density)
    {
        $view = (new HtmlBuilder())->build('<button>Save</button>');
        $widget = $view->getRoot();
        $widget->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $widget->render(new RenderContext(40, 1));
        $widget->setFocused(true);
        $targets = [];
        $view->getSession()->on('click', static function ($event) use (&$targets): void { $targets[] = $event->target; });
        $button = $view->querySelector('button');
        $view->getSession()->focus($button, true);
        $this->assertSame($button, $view->getSession()->getFocusedElement());
        $widget->onInput(static fn () => true);
        $widget->handleInput("\r");
        $this->assertSame([], $targets);
        $widget->onInput(null);
        $widget->handleInput("\r");
        $this->assertSame([$button], $targets);
    }

    #[DataProvider('densities')]
    public function testWritingIdenticalSourceTextRetainsTheComputedFrame(Density $density)
    {
        $view = (new HtmlBuilder())->build('<button>Save</button>');
        $widget = $view->getRoot();
        $widget->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $widget->render(new RenderContext(40, 1));
        $result = $view->getSession()->render();
        $button = $view->querySelector('button');
        $text = $button->firstChild;
        $this->assertInstanceOf(\Dom\Text::class, $text);
        $text->data = 'Save';
        $this->assertSame($text, $button->firstChild);
        $this->assertSame($result, $view->getSession()->render());
        $button->textContent = 'Other';
        $this->assertNotSame($result, $view->getSession()->render());
        $this->assertSame('Other', $button->textContent);
    }

    public static function disabledProfiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield $density->value.' physical' => [$density, true];
            yield $density->value.' semantic' => [$density, false];
        }
    }
}
