<?php
/**
 * 将单文件客户端打包为可执行 phar（可选；typecho.php 本身即可直接运行）
 *
 *   php -d phar.readonly=0 build-phar.php [输出路径]
 */

if (PHP_SAPI !== 'cli') {
    exit("请在命令行运行\n");
}

if (ini_get('phar.readonly') && !in_array('--force', $argv, true)) {
    exit("需要 phar.readonly=0：php -d phar.readonly=0 build-phar.php\n");
}

$source = __DIR__ . '/typecho.php';
$output = isset($argv[1]) && 0 !== strpos($argv[1], '--')
    ? $argv[1]
    : __DIR__ . '/typecho.phar';

// rebuild from scratch: opening a stale/corrupted phar would surface its old manifest
if (file_exists($output)) {
    unlink($output);
}

$phar = new Phar($output);
// NOTE: buildFromDirectory()'s exclude argument misbehaves (any pattern here
// yielded zero entries in testing), so both files ship in the phar — harmless.
$phar->buildFromDirectory(__DIR__);
echo 'entries: ', $phar->count(), "\n";
// classic CLI phar stub (the phpunit.phar pattern): mapPhar + include the entry
// script. createDefaultStub()'s webPhar branch would fail here (no index.php entry).
$phar->setStub("#!/usr/bin/env php\n<?php\nPhar::mapPhar();\ninclude 'phar://' . __FILE__ . '/typecho.php';\n__HALT_COMPILER();");
chmod($output, 0755);

echo "已生成 {$output}（", number_format(filesize($output) / 1024, 1), " KB）\n";
echo "试运行: {$output} --help\n";
