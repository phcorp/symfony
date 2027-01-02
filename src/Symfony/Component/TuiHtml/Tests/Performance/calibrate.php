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
if (3 !== count($arguments)) {
    throw new InvalidArgumentException('Expected source root and autoloader.');
}
require $arguments[2];
$root = realpath($arguments[1]);
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Symfony\\Component\\Tui\\';
    if (str_starts_with($class, $prefix)) {
        require $root.'/src/Symfony/Component/Tui/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    }
}, true, true);
require __DIR__.'/VisualCells.php';
$hash = static fn (string $text): string => hash('sha256', serialize(VisualCells::normalize($text, 8, 2, [229, 229, 229], [0, 0, 0])));
$cases = [
    'invisible blank foreground' => ["\e[31m \e[0m", "\e[34m \e[0m", true],
    'visible foreground' => ["\e[31mX\e[0m", "\e[34mX\e[0m", false],
    'blank background' => ["\e[41m \e[0m", "\e[44m \e[0m", false],
    'underlined blank foreground' => ["\e[4;31m \e[0m", "\e[4;34m \e[0m", false],
    'underline color' => ["\e[4;58;2;255;0;0m \e[0m", "\e[4;58;2;0;0;255m \e[0m", false],
    'reverse blank foreground' => ["\e[7;31m \e[0m", "\e[7;34m \e[0m", false],
    'reverse flag' => ["\e[7m \e[0m", ' ', false],
    'visible attributes' => ["\e[1mX\e[0m", 'X', false],
    'blank attributes' => ["\e[1m \e[0m", ' ', false],
    'glyph' => ['X', 'Y', false],
    'struck blank foreground' => ["\e[9;31m \e[0m", "\e[9;34m \e[0m", false],
    'overlined blank foreground' => ["\e[53;31m \e[0m", "\e[53;34m \e[0m", false],
];
$results = [];
foreach ($cases as $name => [$left, $right, $equal]) {
    $actual = $hash($left) === $hash($right);
    $results[$name] = ['expected_equal' => $equal, 'actual_equal' => $actual];
    if ($actual !== $equal) {
        throw new RuntimeException('Visual calibration failed: '.$name);
    }
}
$sources = [];
foreach (get_declared_classes() as $class) {
    if (str_starts_with($class, 'Symfony\\Component\\Tui\\')) {
        $file = new ReflectionClass($class)->getFileName();
        if (!str_starts_with($file, $root.'/')) {
            throw new RuntimeException('Calibration source escaped: '.$file);
        }
        $sources[$class] = ['path' => $file, 'sha256' => hash_file('sha256', $file)];
    }
}
echo json_encode(['source' => $root, 'cases' => $results, 'classes' => $sources, 'harness' => hash_file('sha256', __DIR__.'/VisualCells.php')], \JSON_PRETTY_PRINT), "\n";
