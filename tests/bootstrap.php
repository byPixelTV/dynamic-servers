<?php

$panel = getenv('PELICAN_PATH') ?: dirname(__DIR__, 2).'/pelican';
if (! is_file($panel.'/vendor/autoload.php')) {
    throw new RuntimeException('Set PELICAN_PATH to a Pelican checkout with Composer dependencies installed.');
}
$loader = require $panel.'/vendor/autoload.php';
$loader->addPsr4('ByPixelTV\\Dynamicservers\\', dirname(__DIR__).'/src');
