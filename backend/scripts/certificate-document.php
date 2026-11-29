<?php

use App\Services\Certificate\CertificateDocumentRenderer;
use App\Services\Certificate\CertificateFontAssets;

if (PHP_SAPI !== 'cli' || $argc !== 3 || ! is_dir($argv[1])) {
    exit(2);
}

require dirname(__DIR__).'/vendor/autoload.php';

try {
    $scratch = $argv[1];
    $job = json_decode(file_get_contents($scratch.'/job.json'), true, 24, JSON_THROW_ON_ERROR);
    $source = $scratch.'/source.'.$job['extension'];
    $renderer = new CertificateDocumentRenderer($scratch.'/mpdf');
    $result = match ($argv[2]) {
        'normalize' => ['page' => $renderer->normalize($source, $job['extension'], $scratch.'/result')],
        'proof' => $renderer->render($source, $job['extension'], $job['configuration'], CertificateFontAssets::SAMPLES[$job['sample']], $scratch.'/result'),
        'issue' => $renderer->render($source, $job['extension'], $job['configuration'], $job['values'], $scratch.'/result'),
    };
    $encoded = json_encode($result, JSON_THROW_ON_ERROR);
    if (file_put_contents($scratch.'/result.json', $encoded) === false) {
        exit(1);
    }
    echo $encoded;
} catch (Throwable) {
    // Input and parser details are intentionally confined to the child process.
    exit(1);
}
