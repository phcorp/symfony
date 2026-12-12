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

final class RetainedButtonInputTest extends TestCase
{
    #[DataProvider('densities')]
    public function testPhysicalEnterAndSpaceActivateTheSameSourceButton(Density $density)
    {
        $view = (new HtmlBuilder())->build('<button>Save</button>');
        $widget = $view->getRoot();
        $widget->setDensity($density);
        $widget->render(new RenderContext(40, 1));
        $widget->setFocused(true);
        $button = $view->querySelector('button');
        $view->getSession()->focus($button, true);
        self::assertSame($button, $view->getSession()->getFocusedElement());
        $targets = [];
        $view->getSession()->on('click', static function ($event) use (&$targets): void { $targets[] = $event->target; });
        $widget->handleInput("\r");
        $widget->handleInput(' ');
        $widget->handleInput('x');
        self::assertSame([$button, $button], $targets);
        self::assertSame($button, $view->getSession()->getFocusedElement());
    }

    #[DataProvider('disabledProfiles')]
    public function testDisabledButtonsCannotBeActivatedByPhysicalOrSemanticInput(Density $density, bool $physical)
    {
        $view = (new HtmlBuilder())->build('<button disabled>Save</button>');
        $widget = $view->getRoot();
        $widget->setDensity($density);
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
        self::assertSame([], $targets);
        self::assertNull($view->getSession()->getFocusedElement());
    }

    #[DataProvider('densities')]
    public function testTheNativeInputHookPrecedesDocumentButtonActivation(Density $density)
    {
        $view = (new HtmlBuilder())->build('<button>Save</button>');
        $widget = $view->getRoot();
        $widget->setDensity($density);
        $widget->render(new RenderContext(40, 1));
        $widget->setFocused(true);
        $targets = [];
        $view->getSession()->on('click', static function ($event) use (&$targets): void { $targets[] = $event->target; });
        $button = $view->querySelector('button');
        $view->getSession()->focus($button, true);
        self::assertSame($button, $view->getSession()->getFocusedElement());
        $widget->onInput(static fn () => true);
        $widget->handleInput("\r");
        self::assertSame([], $targets);
        $widget->onInput(null);
        $widget->handleInput("\r");
        self::assertSame([$button], $targets);
    }

    #[DataProvider('densities')]
    public function testWritingIdenticalSourceTextRetainsTheComputedFrame(Density $density)
    {
        $view = (new HtmlBuilder())->build('<button>Save</button>');
        $widget = $view->getRoot();
        $widget->setDensity($density);
        $widget->render(new RenderContext(40, 1));
        $result = $view->getSession()->render();
        $button = $view->querySelector('button');
        $text = $button->firstChild;
        self::assertInstanceOf(\Dom\Text::class, $text);
        $text->data = 'Save';
        self::assertSame($text, $button->firstChild);
        self::assertSame($result, $view->getSession()->render());
        $button->textContent = 'Other';
        self::assertNotSame($result, $view->getSession()->render());
        self::assertSame('Other', $button->textContent);
    }

    public static function disabledProfiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield $density->value.' physical' => [$density, true];
            yield $density->value.' semantic' => [$density, false];
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
