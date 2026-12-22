<?php
// Command line only: anywhere else, answer 404 with an empty body before doing anything.
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(404);
    exit;
}

/**
 * Writes a PHPUnit configuration that runs one shard of the whole suite: CI runs the suite as several jobs side by
 * side, each with a rig of its own, and every test file is in exactly one of them.
 *
 *     php Tests/rig/shard.php <shard> <of> <configuration to write>
 *     composer test -- -c <configuration>
 *
 * The files are those `phpunit.xml` runs (every `*Test.php` under `Tests/` and under a plugin's `Tests/`). They are
 * dealt out heaviest first, each to the shard that is lightest so far, so that the shards take about as long as
 * each other. A file's weight is the number of its tests; a test of the unit tier or of `Tests/Core` (no site, no
 * request) counts as a hundredth of one. The same files always give the same shards.
 */
$shard = (int) ($argv[1] ?? 0);
$of = (int) ($argv[2] ?? 0);
$target = (string) ($argv[3] ?? '');
if ($of < 1 || $shard < 1 || $shard > $of || $target === '') {
    fwrite(STDERR, "Usage: php Tests/rig/shard.php <shard> <of> <configuration to write>, with 1 <= shard <= of.\n");
    exit(1);
}

$root = dirname(__DIR__, 2);
$files = [];
foreach (array_merge([$root . '/Tests'], glob($root . '/IdnoPlugins/*/Tests', GLOB_ONLYDIR) ?: []) as $directory) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
}
sort($files);

$weights = [];
foreach ($files as $file) {
    $tests = max(1, preg_match_all('/^\s*public function test/m', (string) file_get_contents($root . '/' . $file)));
    $light = str_starts_with($file, 'Tests/Unit/') || str_starts_with($file, 'Tests/Core/');
    $weights[$file] = $light ? $tests / 100 : (float) $tests;
}
// Heaviest first; files of one weight stay in name order (the sort is stable).
uasort($weights, static fn (float $a, float $b): int => $b <=> $a);

$loads = array_fill(1, $of, 0.0);
$mine = [];
foreach ($weights as $file => $weight) {
    $lightest = array_keys($loads, min($loads), true)[0];
    $loads[$lightest] += $weight;
    if ($lightest === $shard) {
        $mine[] = $file;
    }
}
sort($mine);

$base = new DOMDocument();
$base->preserveWhiteSpace = false;
if (!$base->load($root . '/phpunit.xml')) {
    fwrite(STDERR, "Cannot read phpunit.xml.\n");
    exit(1);
}
$phpunit = $base->documentElement;
$phpunit->setAttribute('bootstrap', $root . '/Tests/_bootstrap.php');
foreach (iterator_to_array($phpunit->getElementsByTagName('testsuites')) as $suites) {
    $phpunit->removeChild($suites);
}
$suites = $base->createElement('testsuites');
$suite = $base->createElement('testsuite');
$suite->setAttribute('name', 'Shard ' . $shard . ' of ' . $of);
foreach ($mine as $file) {
    $suite->appendChild($base->createElement('file', $root . '/' . $file));
}
$suites->appendChild($suite);
$phpunit->insertBefore($suites, $phpunit->firstChild);
$base->formatOutput = true;
if ($base->save($target) === false) {
    fwrite(STDERR, "Cannot write \"$target\".\n");
    exit(1);
}

printf("Shard %d of %d: %d of %d test files.\n", $shard, $of, count($mine), count($files));
