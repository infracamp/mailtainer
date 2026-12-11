<?php

require __DIR__ . "/../vendor/autoload.php";
require __DIR__ . "/../config.php";

use Infracamp\Mailtainer\Type\TConfig;
use Phore\CloudTool\PhoreCloudTool;

PhoreCloudTool::Config()->environmentLoader = static function (): array {
    return ['config' => TConfig::fromFile(CONFIG_FILE)];
};
