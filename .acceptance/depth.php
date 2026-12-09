<?php

declare(strict_types=1);

require __DIR__ . '/../tests/bootstrap.php';

use Qisen\PathFilter\PathFilter;

$depth = (int)($argv[1] ?? 1000);

$data = ['leaf' => 'secret'];
for ($i = 0; $i < $depth; $i++) {
    $data = ['n' => $data];
}

try {
    $out = PathFilter::remove($data, ['*.' . str_repeat('n.', $depth) . 'leaf']);
    echo 'ok, top-level keys=' . count($out) . PHP_EOL;
} catch (Throwable $e) {
    echo 'caught ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL;
}
