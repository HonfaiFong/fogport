#!/usr/bin/env php
<?php
chdir(__DIR__);
require_once __DIR__ . '/vendor/autoload.php';
/** @noinspection PhpUnhandledExceptionInspection 启动异常由 PHP CLI 输出并返回失败。 */
support\App::run();
