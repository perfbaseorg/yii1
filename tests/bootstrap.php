<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$yiiBootstrap = dirname(__DIR__) . '/vendor/yiisoft/yii/framework/yii.php';
if (file_exists($yiiBootstrap)) {
    require_once $yiiBootstrap;
}

// Yii 1.1.32 still uses non-canonical casts such as `(double)`, which PHP 8.5
// reports as E_DEPRECATED when the file is compiled. Inside a running Yii
// application CApplication::handleError() turns any reported error into a
// fatal end of the request, so load the affected framework classes up front
// with deprecations silenced. Deprecations raised by this package's own code
// are still reported.
if (PHP_VERSION_ID >= 80500 && class_exists('Yii', false)) {
    $previousErrorReporting = error_reporting();
    error_reporting($previousErrorReporting & ~E_DEPRECATED);

    foreach (['CHttpRequest', 'CPropertyValue', 'CDbColumnSchema', 'CJSON', 'CTimestamp', 'CTypeValidator'] as $yiiClass) {
        class_exists($yiiClass);
    }

    error_reporting($previousErrorReporting);
}
