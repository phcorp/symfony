<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;

final class PackageBoundaryTest extends TestCase
{
    public function testCoreDoesNotDependOnHtmlRendering()
    {
        $core = self::tuiDirectory();
        $violations = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($core)) as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            // Relative to Tui, which may itself be installed in a vendor directory
            if (!$file->isFile() || 'php' !== $file->getExtension() || preg_match('~^/?(vendor|Tests)/~', substr($path, \strlen($core)))) {
                continue;
            }
            if (preg_match('/\\\\Dom\\\\|Symfony\\\\Component\\\\TuiHtml\\\\/', file_get_contents($path))) {
                $violations[] = substr($path, \strlen($core) + 1);
            }
        }
        sort($violations);
        $this->assertSame([], $violations);
    }

    /**
     * The optional libraries are used by the classes that integrate them only, which nothing else refers to, and by
     * classes that check they are installed first: TuiHtml renders HTML without any of them installed (see
     * OptionalDependenciesTest).
     */
    public function testOptionalLibrariesAreUsedByTheirIntegrationsOnly()
    {
        $integrations = [
            'Twig/TuiExtension.php' => 'TuiExtension',
            'Twig/TuiRenderer.php' => 'TuiRenderer',
        ];
        // <tui-markdown>, drawn as written without league/commonmark
        $guarded = ['Content/NativeContentRegistry.php'];
        $component = str_replace('\\', '/', \dirname(__DIR__)).'/';
        $using = [];
        $referring = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($component, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            $relative = substr($path, \strlen($component));
            if ('php' !== $file->getExtension() || preg_match('~^(Tests|vendor|Resources)/~', $relative)) {
                continue;
            }
            // The code, not what comments say about it
            $source = implode('', \array_map(static fn ($token) => \is_array($token) ? (\in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true) ? '' : $token[1]) : $token, token_get_all((string) file_get_contents($path))));
            if (preg_match('/\\b(Twig|League\\\\CommonMark|Tempest|Org\\\\Heigl|Symfony\\\\UX|Symfony\\\\Component\\\\AssetMapper)\\\\/', $source)) {
                $using[] = $relative;
            }
            foreach ($integrations as $integration => $class) {
                if ($relative !== $integration && preg_match('/\\b'.$class.'\\b/', $source)) {
                    $referring[] = $relative.' -> '.$class;
                }
            }
        }
        sort($using);
        $expected = [...array_keys($integrations), ...$guarded];
        sort($expected);
        $this->assertSame($expected, $using);
        $this->assertSame([], $referring);
    }

    public function testNoInternalOfTuiIsUsed()
    {
        $this->assertSame([], self::internalsOfTuiUsed());
    }

    /**
     * The internals of HtmlRenderer that TuiHtml uses, which the composer.json conflict rule pins to the minor version of
     * TuiHtml: the SVG rasterizer, the form controls model and the selector engine. The list may only shrink.
     */
    public function testOnlyTheListedInternalsOfHtmlRendererAreUsed()
    {
        $this->assertSame([
            'Symfony\Component\HtmlRenderer\Css\Selector',
            'Symfony\Component\HtmlRenderer\Form\ControlValue',
            'Symfony\Component\HtmlRenderer\Form\NumberStepper',
            'Symfony\Component\HtmlRenderer\Form\NumericControl',
            'Symfony\Component\HtmlRenderer\Form\SelectOptions',
            'Symfony\Component\HtmlRenderer\Html\EmbeddedContent',
            'Symfony\Component\HtmlRenderer\Html\TreeScope',
            'Symfony\Component\HtmlRenderer\Resource\UrlResolver',
            'Symfony\Component\HtmlRenderer\Vector\Geometry',
            'Symfony\Component\HtmlRenderer\Vector\SvgDocument',
            'Symfony\Component\HtmlRenderer\Vector\SvgStyle',
        ], self::scan(self::htmlRendererDirectory(), 'Symfony\\Component\\HtmlRenderer\\')['used']);
    }

    /**
     * Ambiguous method names need an explicit review of their receivers.
     * attach() and detach() belong to NativeContentRegistry; attachChild() and detachChild() are the protected methods
     * of AbstractWidget DocumentWidget calls.
     */
    public function testTheInternalMethodsOfTuiNamedLikeOnesOfTuiHtmlWereChecked()
    {
        $this->assertSame([
            'Symfony\Component\Tui\Widget\AbstractWidget::attach',
            'Symfony\Component\Tui\Widget\AbstractWidget::detach',
            'Symfony\Component\Tui\Widget\WidgetContext::attachChild',
            'Symfony\Component\Tui\Widget\WidgetContext::detachChild',
        ], self::scan(self::tuiDirectory(), 'Symfony\\Component\\Tui\\')['ambiguous']);
    }

    /**
     * Where the Tui loaded is, the one of the monorepo or the one installed: its files are those its classes come from.
     */
    private static function tuiDirectory(): string
    {
        return str_replace('\\', '/', \dirname((new \ReflectionClass(Tui::class))->getFileName()));
    }

    private static function htmlRendererDirectory(): string
    {
        return str_replace('\\', '/', \dirname((new \ReflectionClass(HtmlRenderer::class))->getFileName()));
    }

    /**
     * The internal classes of Tui imported, its internal static methods called through an imported class, and its
     * internal methods called by a name TuiHtml does not declare too.
     *
     * @return list<string>
     */
    private static function internalsOfTuiUsed(): array
    {
        return self::scan(self::tuiDirectory(), 'Symfony\\Component\\Tui\\')['used'];
    }

    /**
     * The internal classes of a package imported, its internal static methods called through an imported class, and
     * its internal methods called by a name TuiHtml does not declare too.
     *
     * @return array{used: list<string>, ambiguous: list<string>}
     */
    private static function scan(string $directory, string $namespace): array
    {
        $files = static function (string $directory): iterable {
            $directory = str_replace('\\', '/', $directory);
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = str_replace('\\', '/', $file->getPathname());
                // Relative to the component, which may itself be installed in a vendor directory
                if ('php' === $file->getExtension() && !preg_match('~^/?(Tests|vendor|Resources)/~', substr($path, \strlen($directory)))) {
                    yield $path;
                }
            }
        };
        $package = $directory.'/';
        $classes = [];
        $methods = [];
        foreach ($files($package) as $path) {
            $class = $namespace.str_replace('/', '\\', substr($path, \strlen($package), -4));
            if (!class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class)) {
                continue;
            }
            $reflection = new \ReflectionClass($class);
            if (str_contains((string) $reflection->getDocComment(), '@internal')) {
                $classes[$class] = true;
                continue;
            }
            foreach ($reflection->getMethods() as $method) {
                if ($method->class === $class && !$method->isPrivate() && !$method->isConstructor() && str_contains((string) $method->getDocComment(), '@internal')) {
                    $methods[$method->name][] = $class;
                }
            }
        }
        $sources = [];
        $declared = [];
        // The widgets of TuiHtml inherit the methods of AbstractWidget that are not internal: calls to them are by name too
        foreach ((new \ReflectionClass(AbstractWidget::class))->getMethods() as $method) {
            if (!$method->isPrivate() && !str_contains((string) $method->getDocComment(), '@internal')) {
                $declared[$method->name] = true;
            }
        }
        foreach ($files(\dirname(__DIR__)) as $path) {
            $sources[] = $source = file_get_contents($path);
            preg_match_all('/function\s+(\w+)\s*\(/', $source, $matches);
            $declared += array_fill_keys($matches[1], true);
        }
        $used = [];
        $ambiguous = [];
        foreach ($sources as $source) {
            preg_match_all('/^use\s+('.preg_quote($namespace, '/').'[\w\\\\]+)(?:\s+as\s+(\w+))?;/m', $source, $matches, \PREG_SET_ORDER);
            $imports = [];
            foreach ($matches as $match) {
                $class = $match[1];
                $imports[$match[2] ?? '' ?: substr(strrchr('\\'.$class, '\\'), 1)] = $class;
                if (isset($classes[$class])) {
                    $used[$class] = true;
                }
            }
            // Static calls name their class
            preg_match_all('/\b([A-Z]\w*)::(\w+)\(/', $source, $calls, \PREG_SET_ORDER);
            foreach ($calls as [, $alias, $name]) {
                if (isset($imports[$alias]) && \in_array($imports[$alias], $methods[$name] ?? [], true)) {
                    $used[$imports[$alias].'::'.$name] = true;
                }
            }
            // Instance calls, and calls to an inherited method, for the names TuiHtml does not declare
            foreach ($methods as $name => $owners) {
                if (!isset($declared[$name]) && preg_match('/(->|\b(?:parent|self|static)::)'.$name.'\(/', $source)) {
                    foreach ($owners as $owner) {
                        $used[$owner.'::'.$name] = true;
                    }
                }
            }
        }
        foreach ($methods as $name => $owners) {
            foreach (isset($declared[$name]) ? $owners : [] as $owner) {
                $ambiguous[$owner.'::'.$name] = true;
            }
        }
        ksort($used);
        ksort($ambiguous);

        return ['used' => array_keys($used), 'ambiguous' => array_keys($ambiguous)];
    }
}
