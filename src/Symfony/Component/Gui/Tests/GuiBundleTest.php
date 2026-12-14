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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractKernel;
use Symfony\Component\DependencyInjection\Kernel\KernelTrait;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Gui\Command\BuildCommand;
use Symfony\Component\Gui\Config\AppConfig;
use Symfony\Component\Gui\GuiBundle;
use Symfony\Component\Gui\Mapper\HostEvent;
use Symfony\Component\Gui\Mapper\MapContext;
use Symfony\Component\Gui\Mapper\Node;
use Symfony\Component\Gui\Mapper\WidgetMapperInterface;
use Symfony\Component\Tui\Widget\AbstractWidget;

class GuiBundleTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/sf_gui_bundle_test_'.bin2hex(random_bytes(4));
        (new Filesystem())->dumpFile($this->dir.'/composer.json', '{"name": "acme/notes"}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testConfigurationReachesTheServices()
    {
        $kernel = new GuiBundleTestKernel('test', true, $this->dir, ['app' => ['name' => 'Acme Notes', 'version' => '1.2.0'], 'runtime' => ['mode' => 'system']]);
        $kernel->boot();
        $container = $kernel->getContainer();

        $config = $container->get('test.gui.config');
        $this->assertInstanceOf(AppConfig::class, $config);
        $this->assertSame('Acme Notes', $config->getName());
        $this->assertSame('acme.notes', $config->getId());
        $this->assertSame(realpath($this->dir), realpath($config->getProjectDir()));
        $this->assertSame('system', $config->toManifest('linux-x86_64')['launch']['mode']);
    }

    public function testTheBuildCommandIsRegistered()
    {
        $kernel = new GuiBundleTestKernel('test', true, $this->dir, []);
        $kernel->boot();

        $this->assertInstanceOf(BuildCommand::class, $kernel->getContainer()->get('test.gui.command'));
    }

    public function testMappersAreAutoconfigured()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', $this->dir);
        $bundle = new GuiBundle();
        $bundle->build($container);
        $bundle->getContainerExtension()->load([[]], $container);
        $container->register(GuiBundleTestMapper::class, GuiBundleTestMapper::class)->setAutoconfigured(true);
        $container->getDefinition('gui.application')->setPublic(true);
        $container->compile();

        $this->assertArrayHasKey(GuiBundleTestMapper::class, $container->findTaggedServiceIds('gui.widget_mapper'));
    }

    public function testBundledHostsAndVersionFromTheEnvironment()
    {
        $_SERVER['GUI_HOSTS'] = '/opt/hosts';
        $_SERVER['GUI_TEST_VERSION'] = '2.1.0';
        try {
            $kernel = new GuiBundleTestKernel('test', true, $this->dir, ['app' => ['version' => '%env(GUI_TEST_VERSION)%']]);
            $kernel->boot();
            $config = $kernel->getContainer()->get('test.gui.config');
        } finally {
            unset($_SERVER['GUI_HOSTS'], $_SERVER['GUI_TEST_VERSION']);
        }

        $this->assertSame(\dirname(__DIR__).'/Resources', $config->getHostsDir());
        $this->assertSame('2.1.0', $config->getVersion());
    }

    public function testHostsPathIsNotConfigured()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', $this->dir);
        (new GuiBundle())->getContainerExtension()->load([[]], $container);

        $this->assertArrayNotHasKey('path', $container->getParameter('.gui.config')['build']['hosts']);
    }

    public function testInvalidConfiguration()
    {
        $kernel = new GuiBundleTestKernel('test', true, $this->dir, ['runtime' => ['mode' => 'elephc'], 'build' => ['targets' => ['windows-x64']]]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The elephc runtime builds for');

        $kernel->boot();
    }
}

class GuiBundleTestKernel extends AbstractKernel
{
    use KernelTrait;

    public function __construct(string $env, bool $debug, private string $dir, private array $guiConfig)
    {
        parent::__construct($env, $debug);
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function registerBundles(): iterable
    {
        yield new GuiBundle();
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->prependExtensionConfig('gui', $this->guiConfig);
        $container->setAlias('test.gui.config', 'gui.config')->setPublic(true);
        $container->setAlias('test.gui.command', 'console.command.gui_build')->setPublic(true);
    }
}

class GuiBundleTestMapper implements WidgetMapperInterface
{
    public function supports(AbstractWidget $widget): bool
    {
        return false;
    }

    public function map(AbstractWidget $widget, MapContext $context): Node
    {
        return new Node('stack');
    }

    public function handle(AbstractWidget $widget, HostEvent $event): void
    {
    }
}
