<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

require $argv[1];
$directory = __DIR__.'/../Fixtures/Density';
$controlled = in_array('--controlled-rgb', $argv, true);
$source = $controlled ? 'matrix-rgb.html' : 'matrix.html';
$output = $controlled ? 'references-rgb.json' : 'references.json';
$html = file_get_contents($directory.'/'.$source);
if (in_array('--compare-default', $argv, true)) {
    $html = file_get_contents($directory.'/matrix.html');
    $reference = json_decode(file_get_contents($directory.'/references.json'), true, 512, \JSON_THROW_ON_ERROR);
    if ($reference['sourceSha256'] !== hash('sha256', $html)) {
        throw new LogicException('The default-theme diagnostic source differs from its retained reference.');
    }
    $diagnostic = [];
    foreach ($reference['cases'] as $id => $case) {
        $frame = Symfony\Component\TuiHtml\Tests\Density\DocumentScenario::render($html, $case['options']);
        $actual = Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot::normalize($frame, $case['options']['columns'], 40, [229, 229, 229]);
        $differences = 0;
        foreach (array_unique(array_merge(array_keys($actual), array_keys($case['cells']))) as $row) {
            foreach (array_unique(array_merge(array_keys($actual[$row] ?? []), array_keys($case['cells'][$row] ?? []))) as $column) {
                $differences += ($actual[$row][$column] ?? null) !== ($case['cells'][$row][$column] ?? null) ? 1 : 0;
            }
        }
        $diagnostic[$id] = ['equal' => $actual === $case['cells'], 'differentCells' => $differences];
    }
    echo json_encode(['reference' => 'Unchanged retained native default theme; diagnostic only.', 'cases' => $diagnostic], \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR)."\n";

    exit();
}
$renderer = new ReflectionClass(Symfony\Component\TuiHtml\Render\Renderer::class);
$rendererSha = hash_file('sha256', $renderer->getFileName());
if (is_file($directory.'/'.$output)) {
    $previous = json_decode(file_get_contents($directory.'/'.$output), true, 512, \JSON_THROW_ON_ERROR);
    if (isset($previous['referenceRenderer']['sha256']) && $previous['referenceRenderer']['sha256'] !== $rendererSha) {
        throw new LogicException('The retained reference renderer changed. Review its source and select the intended baseline before regenerating.');
    }
}
$cases = [];
foreach (['regular' => 'spacy', 'condensed' => 'condensed'] as $density => $label) {
    foreach ([24, 80] as $columns) {
        foreach ([1, 2] as $dpr) {
            $id = $label.'-'.$columns.'-dpr'.$dpr;
            $options = ['density' => $density, 'columns' => $columns, 'rows' => 40, 'dppx' => $dpr, 'focus' => '#name'];
            $frame = Symfony\Component\TuiHtml\Tests\Compatibility\FacadeScenario::render($html, $options);
            $cases[$id] = ['options' => $options, 'cells' => Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot::normalize($frame, $columns, 40, [229, 229, 229])];
        }
    }
}
file_put_contents(
    $directory.'/'.$output,
    json_encode(
        [
            'sourceSha256' => hash('sha256', $html),
            'referenceRenderer' => [
                'class' => $renderer->getName(),
                'source' => 'Render/Renderer.php',
                'sha256' => $rendererSha,
            ],
            'densityLabels' => ['spacy' => 'Density::Regular', 'condensed' => 'Density::Condensed'],
            'canvas' => ['foreground' => [229, 229, 229], 'background' => [0, 0, 0]],
            'reference' => 'Retained terminal renderer; separate from the Core Chrome reference.',
            'cases' => $cases,
        ],
        \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR,
    )
        ."\n",
);
