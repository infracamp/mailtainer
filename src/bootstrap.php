<?php

require __DIR__ . "/../vendor/autoload.php";
require __DIR__ . "/../config.php";

use Infracamp\Mailtainer\Type\TConfig;
use Phore\CloudTool\PhoreCloudTool;

if (getenv('MAILTAINER_RENDER_DEBUG') === '1') {
    phore_log()->setLogLevel(\Psr\Log\LogLevel::DEBUG);
}

$cloud = PhoreCloudTool::Config();
$cloud->watchFiles = [CONFIG_FILE];
$cloud->stateFile = '/run/mailtainer/config.json';
$cloud->beforeRender = '/opt/src/bin/validata-domain-config.php';
$cloud->environmentLoader = static fn (): array => ['config' => TConfig::fromFile(CONFIG_FILE)];
$cloud->afterRender = static function (): void {
    // Paket-Defaults vor dem Dienststart erkennen.
    $source = '/opt/etc/dovecot/dovecot.conf.php';
    $target = '/etc/dovecot/dovecot.conf';
    $template = phore_file($source)->get_contents();
    $rendered = phore_file($target)->get_contents();
    foreach (['dovecot_config_version', 'dovecot_storage_version'] as $key) {
        $pattern = "/^$key\\h*=\\h*(.+)$/m";
        if (!preg_match($pattern, $template, $expected)
            || !preg_match($pattern, $rendered, $actual) || $expected[1] !== $actual[1]) {
            throw new RuntimeException("Dovecot $key mismatch between $source and $target");
        }
    }

    // Neue atomare Dateien sind privat. Nur die jeweilige Dienstgruppe benötigt Lesezugriff.
    $groups = [
        'dovecot/users.php' => 'dovecot',
        'postfix/virtual_*' => 'postfix',
        'opendkim/*' => 'opendkim',
        'rspamd/local.d/*' => '_rspamd',
        'rspamd/rspamd.local.lua.php' => '_rspamd',
    ];
    foreach ($groups as $pattern => $group) {
        foreach (glob("/opt/etc/$pattern") as $templatePath) {
            $path = preg_replace('/\.php$/', '', substr($templatePath, 4));
            if (is_link($path) || !is_file($path) || !chgrp($path, $group) || !chmod($path, 0640)) {
                throw new RuntimeException("Cannot grant group $group read access to $path");
            }
        }
    }
};
$cloud->onChange = '/opt/scripts/restart-services.sh';
