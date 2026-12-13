<?php

use App\Services\Training\EnglishScoreWorkbook;

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    exit(1);
}
require dirname(__DIR__).'/vendor/autoload.php';

set_error_handler(static function (int $level) {
    if (error_reporting() & $level && $level === E_WARNING) {
        throw new ErrorException();
    }
    return true;
});
try {
    $result = ['rows' => (new EnglishScoreWorkbook)->parse($argv[1])];
} catch (DomainException $error) {
    $result = ['error' => $error->getMessage()];
} catch (Throwable) {
    $result = ['error' => 'invalid_workbook'];
}
exit(file_put_contents($argv[2], json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) === false ? 1 : 0);
