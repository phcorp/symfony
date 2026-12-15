<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Resource;

use PHPUnit\Framework\TestCase;
use Symfony\Component\AssetMapper\AssetMapper;
use Symfony\Component\AssetMapper\AssetMapperCompiler;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\AssetMapperRepository;
use Symfony\Component\AssetMapper\CompiledAssetMapperConfigReader;
use Symfony\Component\AssetMapper\Compiler\AssetCompilerInterface;
use Symfony\Component\AssetMapper\Compiler\CssAssetUrlCompiler;
use Symfony\Component\AssetMapper\Factory\MappedAssetFactory;
use Symfony\Component\AssetMapper\MappedAsset;
use Symfony\Component\AssetMapper\Path\PublicAssetsPathResolver;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\AssetMapperResourceLoader;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\UX\TwigComponent\ComponentAttributes;
use Symfony\UX\TwigComponent\ComponentFactory;
use Symfony\UX\TwigComponent\ComponentProperties;
use Symfony\UX\TwigComponent\ComponentRenderer;
use Symfony\UX\TwigComponent\ComponentStack;
use Symfony\UX\TwigComponent\ComponentTemplateFinder;
use Symfony\UX\TwigComponent\Twig\ComponentExtension;
use Symfony\UX\TwigComponent\Twig\ComponentLexer;
use Symfony\UX\TwigComponent\Twig\ComponentRuntime;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Runtime\EscaperRuntime;
use Twig\RuntimeLoader\FactoryRuntimeLoader;
use Twig\TwigFunction;

final class TemplateResourcesTest extends TestCase
{
    public function testTwigEvaluationPreservesEscapingAndInteractiveForms()
    {
        if (!class_exists(Environment::class)) {
            $this->markTestSkipped('The optional Twig package is not installed.');
        }
        $twig = new Environment(new ArrayLoader(['form' => '<form><p id="text">{{ text }}</p><input name="name" value="{{ name }}"></form>']));
        $session = new HtmlRenderer()->createSession($twig->render('form', ['text' => '<b>Hello</b>', 'name' => 'Ada']), new RenderingContext(400, 200));
        $document = $session->getDocument();
        $this->assertSame('<b>Hello</b>', $document->getElementById('text')->textContent);
        $this->assertNull($document->querySelector('b'));
        $input = $document->querySelector('input');
        $session->setValue($input, 'Grace');
        $this->assertSame(['name' => 'Grace'], $session->submit($document->querySelector('form'))->values);
        $this->assertSame('Ada', $input->getAttribute('value'));
    }

    public function testTwigComponentsAndMappedCompiledAssetsRenderWithoutAKernel()
    {
        if (!class_exists(ComponentFactory::class) || !class_exists(AssetMapper::class)) {
            $this->markTestSkipped('The optional TwigComponent and AssetMapper packages are not installed.');
        }
        $directory = sys_get_temp_dir().'/html-renderer-assets-'.bin2hex(random_bytes(6));
        mkdir($directory, 0o700);
        file_put_contents($directory.'/app.css', '@import "./theme.css"; #card { width: 40px }');
        file_put_contents($directory.'/theme.css', '.card { color: rgb(18, 52, 86); background-image: url("./icon.svg") }');
        file_put_contents($directory.'/icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="4" height="2"><rect width="4" height="2" fill="blue"/></svg>');
        try {
            $mapper = null;
            $compiler = new AssetMapperCompiler([new class implements AssetCompilerInterface {
                public function supports(MappedAsset $asset): bool
                {
                    return 'css' === $asset->publicExtension;
                }

                public function compile(string $content, MappedAsset $asset, AssetMapperInterface $assetMapper): string
                {
                    return str_replace('40px', '80.5px', $content);
                }
            }, new CssAssetUrlCompiler()], static function () use (&$mapper): AssetMapperInterface {
                return $mapper ?? throw new \LogicException('The mapper must be initialized before compilation.');
            });
            $mapper = new AssetMapper(new AssetMapperRepository([$directory => ''], $directory), new MappedAssetFactory(new PublicAssetsPathResolver(), $compiler, $directory.'/vendor'), new CompiledAssetMapperConfigReader($directory.'/compiled'));
            $loader = new ArrayLoader([
                'page' => '<link rel="stylesheet" href="{{ asset("app.css") }}"><twig:Card title="{{ title }}" id="card"><p id="body">{{ text }}</p><img id="image" src="{{ asset("icon.svg") }}"></twig:Card>',
                'components/Card.html.twig' => '{% props title %}<section{{ attributes.defaults({class: "card"}) }}><h2>{{ title }}</h2>{% block content %}{% endblock %}</section>',
            ]);
            $twig = new Environment($loader);
            $twig->setLexer(new ComponentLexer($twig));
            $twig->addExtension(new ComponentExtension());
            $twig->addFunction(new TwigFunction('asset', $mapper->getPublicPath(...)));
            $twig->getRuntime(EscaperRuntime::class)->addSafeClass(ComponentAttributes::class, ['html']);
            $dispatcher = new EventDispatcher();
            $accessor = PropertyAccess::createPropertyAccessor();
            $stack = new ComponentStack();
            $factory = new ComponentFactory(new ComponentTemplateFinder($loader, 'components'), new ServiceLocator([]), $accessor, $dispatcher, [], [], $twig);
            $components = new ComponentRenderer($twig, $dispatcher, $factory, new ComponentProperties($accessor), $stack);
            $twig->addRuntimeLoader(new FactoryRuntimeLoader([ComponentRuntime::class => static fn () => new ComponentRuntime($components, new ServiceLocator([]), $stack)]));
            $html = $twig->render('page', ['title' => 'Mapped components', 'text' => '<b>Escaped</b>']);
            $resources = new ResourceLoader(new AssetMapperResourceLoader($mapper)->load(...));
            $result = new HtmlRenderer()->render($html, new RenderingContext(400, 300, null, $resources));
            $document = $result->getDocument();
            $card = $document->getElementById('card');
            $this->assertSame('Mapped components', $card->querySelector('h2')->textContent);
            $this->assertSame('<b>Escaped</b>', $document->getElementById('body')->textContent);
            $this->assertNull($document->querySelector('b'));
            $this->assertSame('80.5px', $result->getComputedStyle($card)['width']);
            $this->assertSame(80.5, $result->getBounds($card)[0]->width);
            $this->assertSame('#123456', $result->getComputedStyle($card)['color']);
            $operations = $result->getDisplayList()->getOperations();
            $this->assertCount(1, array_filter($operations, static fn (array $operation): bool => 'svg' === $operation['type']));
            $this->assertCount(1, array_filter($operations, static fn (array $operation): bool => 'background-image' === $operation['type']));
            $this->assertStringContainsString('/assets/app-', $html);
            $this->assertStringContainsString('40px', file_get_contents($directory.'/app.css'));
        } finally {
            new Filesystem()->remove($directory);
        }
    }
}
