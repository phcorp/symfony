<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Gui\Application;
use Symfony\Component\Gui\Exception\InvalidArgumentException;
use Symfony\Component\Gui\Exception\LogicException;
use Symfony\Component\Gui\Mapper\HostEvent;
use Symfony\Component\Gui\Mapper\MapContext;
use Symfony\Component\Gui\Mapper\Node;
use Symfony\Component\Gui\Mapper\WidgetMapperInterface;
use Symfony\Component\Gui\Render\HostFrameWriter;
use Symfony\Component\Gui\Render\NativeRenderer;
use Symfony\Component\Gui\Tests\Fixtures\HostStub;
use Symfony\Component\Gui\Tests\Fixtures\WrappingRenderer;
use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\TextWidget;

class ApplicationTest extends TestCase
{
    public function testARendererSelectedInAWindowMustBeNative()
    {
        $host = new HostStub();
        $app = new Application(connection: $host->connection);
        $app->getTui()->setRenderer(new Renderer());

        try {
            $app->run();
            $this->fail('A renderer that is not native does not run.');
        } catch (LogicException $e) {
            $this->assertStringContainsString(\sprintf('give the "%s" to "%s::setRenderer()"', Renderer::class, Application::class), $e->getMessage());
        }

        $this->assertSame([['type' => 'bye', 'status' => 1]], $host->receive(), 'The host is told, and gets no terminal output');
    }

    public function testANativeRendererReplacedNoLongerListensToTheHost()
    {
        $host = new HostStub();
        $tui = (new Application(connection: $host->connection))->getTui();
        $listeners = static fn (): array => \array_map(\count(...), (new \ReflectionProperty($host->connection, 'listeners'))->getValue($host->connection));
        $before = $listeners();

        $tui->setRenderer($native = new NativeRenderer());

        $this->assertSame($native, $tui->getRenderer());
        $this->assertSame($before, $listeners());
    }

    public function testANativeRendererGivenToTheTuiDrawsInTheWindowOnceTheApplicationRuns()
    {
        $host = new HostStub();
        $app = new Application(connection: $host->connection);
        $tui = $app->getTui();
        $tui->add(new TextWidget('Hello'));
        $tui->setRenderer($native = new NativeRenderer());
        $tui->onTick(static function () use ($tui): void {
            $tui->processRender();
            $tui->stop();
        });

        $app->run();

        $this->assertInstanceOf(HostFrameWriter::class, $writer = $tui->getFrameWriter());
        $this->assertSame($native, $writer->getRenderer());
        $kinds = [];
        foreach ($host->receive() as $message) {
            array_push($kinds, ...array_column($message['ops'] ?? [], 'kind'));
        }
        $this->assertContains('label', $kinds);
    }

    public function testARendererThatFailsToBeSelectedDoesNotListenToTheHost()
    {
        $host = new HostStub();
        $app = new Application(new StyleSheet(), connection: $host->connection);
        $keys = $app->getTui()->getTerminal()->getEventDispatcher();
        $listeners = static fn (): array => \array_map(\count(...), (new \ReflectionProperty($host->connection, 'listeners'))->getValue($host->connection)) + ['keys' => \count($keys->getListeners(InputEvent::class))];
        $before = $listeners();

        try {
            $app->setRenderer(new class(new Renderer()) extends WrappingRenderer {
                public function addStyleSheet(StyleSheet $styleSheet): void
                {
                    throw new \RuntimeException('No styles.');
                }
            });
            $this->fail('The renderer fails.');
        } catch (\RuntimeException $e) {
            $this->assertSame('No styles.', $e->getMessage());
        }

        $this->assertSame($before, $listeners());
    }

    public function testTheApplicationDrawsWithTheRendererItIsGivenAndItsMappers()
    {
        $host = new HostStub();
        $app = new Application(mappers: [new class implements WidgetMapperInterface {
            public function supports(AbstractWidget $widget): bool
            {
                return $widget instanceof TextWidget;
            }

            public function map(AbstractWidget $widget, MapContext $context): Node
            {
                return new Node('label', ['text' => 'Mapped']);
            }

            public function handle(AbstractWidget $widget, HostEvent $event): void
            {
            }
        }], connection: $host->connection);
        $app->getTui()->add(new TextWidget('Hello'));

        $app->setRenderer($renderer = new Renderer());

        $this->assertSame($renderer, $app->getTui()->getRenderer()->getDecoratedRenderer());
        $this->frame($app->getTui(), $host);
        $this->assertSame('Mapped', $host->nodes[$host->find('label')]['props']['text'] ?? null);
    }

    public function testTheApplicationGivesItsRendererToATerminal()
    {
        $app = new Application(connection: false);

        $app->setRenderer($renderer = new Renderer());

        $this->assertSame($renderer, $app->getTui()->getRenderer());
    }

    public static function provideMenus(): iterable
    {
        yield 'a shortcut' => [['id' => 'save', 'label' => 'Save', 'shortcut' => 'ctrl+s'], null];
        yield 'no shortcut' => [['id' => 'save', 'label' => 'Save', 'shortcut' => null], null];
        yield 'an unknown key' => [['id' => 'save', 'label' => 'Save', 'shortcut' => 'ctrl+nope'], 'The shortcut "ctrl+nope" of the "save" item'];
        yield 'an unknown modifier' => [['id' => 'save', 'label' => 'Save', 'shortcut' => 'cmd+s'], 'The shortcut "cmd+s" of the "save" item'];
        yield 'not a string' => [['id' => 'save', 'label' => 'Save', 'shortcut' => 1], 'The shortcut of the "save" item must be a key id'];
    }

    #[DataProvider('provideMenus')]
    public function testMenuShortcuts(array $item, ?string $error)
    {
        $host = new HostStub();
        $app = new Application(connection: $host->connection);
        if (null !== $error) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage($error);
        }

        $app->setMenus([['title' => 'File', 'items' => [$item]]]);

        $this->assertSame('menu', $host->receive()[0]['type']);
    }

    private function frame(Tui $tui, HostStub $host): void
    {
        $tui->start();
        $tui->requestRender();
        $tui->processRender();
        $host->receive();
        $tui->stop();
    }
}
