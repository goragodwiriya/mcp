<?php
/**
 * Test runner — รัน test_*.php ทุกไฟล์แล้วสรุปผลรวม
 *
 * วิธีใช้: php tests/run_all.php [--filter=keyword]
 */
declare (strict_types = 1);

$filter = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--filter=')) {
        $filter = substr($arg, strlen('--filter='));
    }
}

$files = glob(__DIR__.'/test_*.php');
sort($files);
if ($filter !== null) {
    $files = array_values(array_filter($files, static fn(string $f): bool => str_contains(basename($f), $filter)));
}
if (empty($files)) {
    echo "ไม่พบไฟล์ test ที่ตรงกับเงื่อนไข\n";
    exit(1);
}

$failures = [];
$startedAt = microtime(true);
foreach ($files as $file) {
    $label = basename($file);
    echo "\n━━━ $label ━━━\n";
    passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg($file), $exitCode);
    if ($exitCode !== 0) {
        $failures[] = $label;
    }
}

$elapsed = round(microtime(true) - $startedAt, 1);
$total = count($files);
$failed = count($failures);
echo "\n══════════════════════════════════════\n";
echo 'สรุป: ผ่าน '.($total - $failed)." | ล้มเหลว $failed | รวม $total ไฟล์ ({$elapsed}s)\n";
if ($failed > 0) {
    echo "ไฟล์ที่ล้มเหลว:\n";
    foreach ($failures as $label) {
        echo "  ❌ $label\n";
    }
}
exit($failed > 0 ? 1 : 0);
