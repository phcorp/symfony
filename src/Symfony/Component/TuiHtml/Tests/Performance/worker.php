<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

$arguments = $_SERVER['argv'] ?? [];
if (6 !== count($arguments)) {
    throw new InvalidArgumentException('Expected source root, generation, workload, paragraph count and autoloader.');
}
[$script, $sourceRoot, $generation, $workload, $count, $autoload] = $arguments;
$sourceRoot = realpath($sourceRoot) ?: throw new RuntimeException('Missing selected source.');
$selectedManifest = json_decode(file_get_contents($sourceRoot.'/source-manifest.json'), true, 512, \JSON_THROW_ON_ERROR);
foreach ($selectedManifest as $relative => $sha) {
    if (hash_file('sha256', $sourceRoot.'/'.$relative) !== $sha) {
        throw new RuntimeException('Selected resource mismatch before work: '.$relative);
    }
}
$legacy = 'native' !== $generation;
$legacyNamespace = 'Symfony\\Bridge\\TuiHtml\\';
$builderClass = ('native' === $generation ? 'Symfony\\Component\\TuiHtml\\' : $legacyNamespace).'Html\\HtmlBuilder';
$legacyRendererClass = $legacyNamespace.'Render\\Renderer';
$mediaClass = ('native' === $generation ? 'Symfony\\Component\\TuiHtml\\' : $legacyNamespace).'Style\\MediaContext';
$containerStateClass = $legacyNamespace.'Internal\\ContainerState';
if (!in_array($generation, ['baseline', 'native'], true) || !in_array($workload, ['unchanged', 'text', 'class', 'scroll'], true) || !in_array((int) $count, [24, 200, 1000], true)) {
    throw new InvalidArgumentException('Unknown protocol arguments.');
}
require $autoload;
spl_autoload_register(static function (string $class) use ($sourceRoot): void {
    foreach (['Symfony\\Bridge\\TuiHtml\\' => 'src/Symfony/Bridge/TuiHtml', 'Symfony\\Component\\TuiHtml\\' => 'src/Symfony/Component/TuiHtml', 'Symfony\\Component\\Tui\\' => 'src/Symfony/Component/Tui', 'Symfony\\Component\\HtmlRenderer\\' => 'src/Symfony/Component/HtmlRenderer'] as $prefix => $package) {
        if (str_starts_with($class, $prefix)) {
            $path = $sourceRoot.'/'.$package.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (!is_file($path)) {
                throw new RuntimeException('Class absent from selected source: '.$class);
            }
            require $path;

            return;
        }
    }
}, true, true);
require __DIR__.'/VisualCells.php';
$cpu = static function (): float {
    $time = getrusage();

    return ($time['ru_utime.tv_sec'] + $time['ru_stime.tv_sec']) * 1000 + ($time['ru_utime.tv_usec'] + $time['ru_stime.tv_usec']) / 1000;
};
require __DIR__.'/workload.php';
$html = benchmarkHtml((int) $count);
$schemeClass = ($legacy ? $legacyNamespace : 'Symfony\\Component\\TuiHtml\\').'Style\\ColorScheme';
$densityClass = ($legacy ? $legacyNamespace : 'Symfony\\Component\\TuiHtml\\').'Style\\Density';
$media = new $mediaClass(100, 40, $schemeClass::Dark, $densityClass::Regular, false, false, false, null, false, 16777216, false);
$terminal = new Symfony\Component\Tui\Terminal\VirtualTerminal(100, 40);
$screen = new Symfony\Component\Tui\Terminal\ScreenBuffer(100, 40);
$renderer = $legacy ? new $legacyRendererClass() : new Symfony\Component\Tui\Render\Renderer();
if ($legacy) {
    $renderer->setMediaContext($media);
}
$tui = new Symfony\Component\Tui\Tui(null, $terminal, null, null, $renderer);
$tui->start();
$startCpu = $cpu();
$startWall = hrtime(true);
if ($legacy) {
    $view = new $builderClass()->build($html);
} else {
    $view = new Symfony\Component\TuiHtml\Html\HtmlBuilder()->build($html);
    $view->getRoot()->setMediaContext($media);
}
$view->mount($tui);
if ($tui->getRenderer() !== $renderer || ($legacy && !$renderer instanceof $legacyRendererClass)) {
    throw new RuntimeException('Requested real renderer was not installed.');
}
$stableParagraph = $view->getById('p10');
$tui->setFocus(null);
$build = ['cpu_ms' => $cpu() - $startCpu, 'wall_ms' => (hrtime(true) - $startWall) / 1e6];
$frames = [];
$hashes = [];
$scrollWitnesses = [];
$focusWitnesses = [];
$focusState = static function () use ($tui, $view, $generation, $stableParagraph): array {
    if ($view->getById('p10') !== $stableParagraph) {
        throw new RuntimeException('Unchanged source owner was replaced.');
    }
    $tuiFocus = $tui->getFocus();
    $element = 'native' === $generation ? $view->getSession()->getFocusedElement() : $tuiFocus;
    if (null !== $tuiFocus || null !== $element) {
        throw new RuntimeException('No-focus benchmark setup was not retained.');
    }

    return ['tui' => null, 'document' => null];
};
$focusWitnesses['prepared'] = $focusState();
try {
    $render = static function (string $phase, ?float $totalCpu = null, ?int $totalWall = null) use ($tui, $terminal, $screen, $cpu, $generation, $legacy, $containerStateClass, $workload, $view, $focusState, &$frames, &$hashes, &$scrollWitnesses, &$focusWitnesses): void {
        $terminal->clearOutput();
        $tui->requestRender();
        $startCpu = $cpu();
        $startWall = hrtime(true);
        $tui->processRender();
        $endCpu = $cpu();
        $endWall = hrtime(true);
        $frames[$phase] = ['cpu_ms' => $endCpu - $startCpu, 'wall_ms' => ($endWall - $startWall) / 1e6, 'end_to_end' => ['cpu_ms' => $endCpu - ($totalCpu ?? $startCpu), 'wall_ms' => ($endWall - ($totalWall ?? $startWall)) / 1e6]];
        // Reconstruct the physical frame outside the timed region.
        $screen->write($terminal->getOutput());
        $focusWitnesses[$phase] = $focusState();
        if ('scroll' === $workload) {
            $offset = $legacy ? $containerStateClass::of($view->getById('scroller'))->getScrollTop() : $view->getSession()->render()->getScrollGeometry($view->getById('scroller'))->offsetY / 16;
            $expected = 'cold' === $phase || (int) substr($phase, 5) % 2 ? 0.0 : 5.0;
            if ((float) $offset !== $expected) {
                throw new RuntimeException('Scroll state did not reach the requested row: '.$phase.' '.$offset);
            }
            $scrollWitnesses[$phase] = ['rows' => $offset, 'expected_rows' => $expected];
        }

        if ($directory = getenv('BENCH_PAYLOAD_DIR')) {
            file_put_contents($directory.'/'.$generation.'-'.$workload.'-'.$phase.'.txt', $screen->getStyledScreen());
        }
        $hashes[$phase] = ['text' => hash('sha256', $screen->getScreen()), 'styled' => hash('sha256', $screen->getStyledScreen()), 'visual' => hash('sha256', serialize(VisualCells::normalize($screen->getStyledScreen(), 100, 40, [229, 229, 229], [0, 0, 0]))), 'terminal_bytes' => strlen($terminal->getOutput())];
    };
    $render('cold', $startCpu, $startWall);
    for ($round = 0; $round < 12; ++$round) {
        $mutationCpu = $cpu();
        $mutationWall = hrtime(true);
        if ('text' === $workload) {
            $value = $round % 2 ? '<p>One</p>' : '<p>Two</p>';
            if ($legacy) {
                $view->setInnerHtml('slot', $value);
            } else {
                $view->getById('slot')->innerHTML = $value;
                $view->getSession()->invalidate();
            }
        } elseif ('class' === $workload) {
            if ($legacy) {
                $view->getById('p10')->setStyleClasses($round % 2 ? [] : ['changed']);
            } else {
                $view->getById('p10')->setAttribute('class', $round % 2 ? '' : 'changed');
                $view->getSession()->invalidate();
            }
        } elseif ('scroll' === $workload) {
            if ($legacy) {
                $containerStateClass::of($view->getById('scroller'))->scrollTo($round % 2 ? 0 : 5);
                $view->getById('scroller')->invalidate();
            } else {
                $view->getSession()->scroll($view->getById('scroller'), 0, $round % 2 ? 0 : 80);
            }
        }
        $mutation = ['cpu_ms' => $cpu() - $mutationCpu, 'wall_ms' => (hrtime(true) - $mutationWall) / 1e6];
        $render('round'.$round, $mutationCpu, $mutationWall);
        $frames['round'.$round]['mutation'] = $mutation;
    }
    if ('unchanged' !== $workload && ($hashes['cold']['visual'] === $hashes['round0']['visual'] || $hashes['cold']['visual'] !== $hashes['round1']['visual'])) {
        throw new RuntimeException('Mutation did not change cells, or restoring the original state did not restore the complete visual frame.');
    }
    $loaded = [];
    foreach (array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits()) as $class) {
        if (str_starts_with($class, 'Symfony\\Bridge\\TuiHtml\\') || str_starts_with($class, 'Symfony\\Component\\Tui\\') || str_starts_with($class, 'Symfony\\Component\\TuiHtml\\') || str_starts_with($class, 'Symfony\\Component\\HtmlRenderer\\')) {
            $file = (new ReflectionClass($class))->getFileName();
            if (!str_starts_with($file, $sourceRoot.'/')) {
                throw new RuntimeException('Selected source escaped: '.$class.' '.$file);
            }
            $relative = substr($file, strlen($sourceRoot) + 1);
            $sha = hash_file('sha256', $file);
            if (($selectedManifest[$relative] ?? null) !== $sha) {
                throw new RuntimeException('Loaded class differs from selected manifest: '.$class);
            }
            $loaded[$class] = ['file' => $file, 'sha256' => $sha];
        }
    }
    foreach ($selectedManifest as $relative => $sha) {
        if (hash_file('sha256', $sourceRoot.'/'.$relative) !== $sha) {
            throw new RuntimeException('Selected source/resource changed during work: '.$relative);
        }
    }
    $visualFile = new ReflectionClass(VisualCells::class)->getFileName();
    if (realpath(dirname($visualFile)) !== realpath(__DIR__)) {
        throw new RuntimeException('Visual harness escaped frozen worker directory.');
    }
    $harnessFiles = ['worker' => __FILE__, 'visual' => $visualFile];
    $harness = [];
    foreach (['worker.php', 'VisualCells.php', 'compare-renderers.py', 'calibrate.php', 'workload.php'] as $file) {
        $harness[$file] = hash_file('sha256', __DIR__.'/'.$file);
    }
    echo json_encode(
        [
            'harness' => $harness,
            'harness_files' => $harnessFiles,
            'source' => $sourceRoot,
            'generation' => $generation,
            'workload' => $workload,
            'paragraphs' => (int) $count,
            'php' => \PHP_VERSION,
            'int_size' => \PHP_INT_SIZE,
            'pcov' => ini_get('pcov.enabled'),
            'opcache_cli' => ini_get('opcache.enable_cli'),
            'html_sha256' => hash('sha256', $html),
            'renderer_class' => $renderer::class,
            'media' => get_object_vars($media),
            'selected_manifest_sha256' => hash_file('sha256', $sourceRoot.'/source-manifest.json'),
            'build' => $build,
            'frames' => $frames,
            'hashes' => $hashes,
            'scroll_witnesses' => $scrollWitnesses,
            'focus_witnesses' => $focusWitnesses,
            'cursor_witness' => 'ScreenBuffer has no public cursor-state accessor; no focused editing control in this workload',
            'peak_bytes' => memory_get_peak_usage(true),
            'loaded' => $loaded,
        ],
        \JSON_THROW_ON_ERROR,
    ),
    "\n"
    ;
} finally {
    $view->unmount();
    $tui->stop();
}
