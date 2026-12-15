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
$directory = __DIR__.'/../Fixtures/BrowserReference';
$manifest = json_decode(file_get_contents($directory.'/manifest.json'), true, 512, \JSON_THROW_ON_ERROR);
$report = ['browser' => $manifest['browser'], 'cases' => []];
foreach ($manifest['cases'] as $case) {
    try {
        $result = Symfony\Component\HtmlRenderer\Tests\BrowserReference\ChromeFixture::compare($case, $directory);
        $report['cases'][$case['id']] = ['differences' => $result['differences'], 'operationCount' => count($result['operations'])];
    } catch (Throwable $error) {
        $report['cases'][$case['id']] = ['error' => $error->getMessage()];
    }
}
echo json_encode($report, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n";
