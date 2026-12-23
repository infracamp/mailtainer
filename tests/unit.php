<?php

require __DIR__ . '/../vendor/autoload.php';

use Infracamp\Mailtainer\Type\TConfig;
use Infracamp\Mailtainer\Type\TSpamFilter;

function check(bool $result, string $test): void
{
    if (!$result) {
        throw new RuntimeException("FAIL: $test");
    }
    echo "PASS: $test\n";
}

function invalid(callable $fn, string $expected, ?string $forbidden = null): void
{
    try {
        $fn();
    } catch (InvalidArgumentException | RuntimeException $error) {
        check(str_contains($error->getMessage(), $expected), "error contains $expected");
        if ($forbidden !== null) {
            check(!str_contains($error->getMessage(), $forbidden), "error redacts sensitive value");
        }
        return;
    }
    throw new RuntimeException("FAIL: expected validation failure: $expected");
}

$file = '/data/test.yml';
$defaults = TSpamFilter::fromYaml([], $file);
$ipOnly = TSpamFilter::fromYaml(['trusted_relays' => [['ip' => '192.0.2.11']]], $file);
check($ipOnly->trustedRelays[0]['ip'] === '192.0.2.11', 'relay needs only an IP');
invalid(fn () => TSpamFilter::fromYaml(['exceptions' => [
    ['name' => 'wildcard', 'match' => ['sender_email' => '*@example.test']],
]], $file), 'one exact sender_email');
invalid(fn () => TSpamFilter::fromYaml(['exceptions' => [
    ['name' => 'device', 'match' => ['sender_email' => 'device@example.test'],
        'disable_checks' => ['clamav']],
]], $file), 'one exact sender_email');
check(!$defaults->greylisting, 'greylisting disabled by default');
check(TSpamFilter::fromYaml(['greylisting' => true], $file)->greylisting, 'greylisting opt-in');
invalid(fn () => TSpamFilter::fromYaml(['greylisting' => 'true'], $file), 'spam_filter.greylisting');
check($defaults->enabled && $defaults->autoLearn && !$defaults->exceptions, 'spam defaults');
$filter = TSpamFilter::fromYaml([
    'enabled' => false,
    'auto_learn' => false,
    'trusted_relays' => [['ip' => '192.0.2.10', 'name' => 'MX.EXAMPLE.TEST']],
    'exceptions' => [
        ['name' => 'scanner', 'match' => ['smtp_user' => 'Scanner@example.test'],
            'disable_checks' => ['spf', 'greylisting', 'spf']],
        ['name' => 'device', 'match' => ['sender_email' => 'Device+42@example.test']],
        ['name' => 'partner', 'match' => ['sender_domain' => 'partner.example.test', 'dmarc' => 'pass'],
            'score_adjustment' => -3],
    ],
], $file);
check(!$filter->enabled && !$filter->autoLearn, 'boolean flags');
check($filter->trustedRelays[0]['name'] === 'mx.example.test', 'relay hostname normalized');
check($filter->exceptions[0]['smtp_user'] === 'scanner@example.test', 'SMTP user normalized');
check($filter->exceptions[0]['disable_checks'] === ['spf', 'greylisting'], 'checks deduplicated');
check($filter->exceptions[1]['sender_email'] === 'device+42@example.test', 'exact sender normalized');
check($filter->exceptions[2]['score_adjustment'] === -3.0, 'partner score');
invalid(fn () => TSpamFilter::fromYaml(['enabled' => 'false'], $file),
    '/data/test.yml: spam_filter.enabled: expected true or false; value="false"');
invalid(fn () => TSpamFilter::fromYaml(['trusted_relays' => [
    ['name' => 'mx.example.test', 'ip' => '192.168.1.999'],
]], $file), 'spam_filter.trusted_relays[0].ip: expected one IPv4 or IPv6 address; value="192.168.1.999"');
invalid(fn () => TSpamFilter::fromYaml(['trusted_relays' => [
    ['name' => 'mx.example.test', 'ip' => '127.0.0.1'],
]], $file), 'value=127.0.0.1');
invalid(fn () => TSpamFilter::fromYaml(['exceptions' => [
    ['name' => 'partner', 'match' => ['sender_domain' => 'partner.example.test', 'dmarc' => 'fail'],
        'score_adjustment' => -3],
]], $file), 'requires dmarc: pass');
invalid(fn () => TSpamFilter::fromYaml(['exceptions' => [
    ['name' => 'scanner', 'match' => ['smtp_user' => 'scanner@example.test'],
        'disable_checks' => ['clamav']],
]], $file), 'disable_checks[0]');
invalid(fn () => TSpamFilter::fromYaml(['unknown' => true], $file), 'spam_filter.unknown');

$fixture = tempnam(sys_get_temp_dir(), 'mailtainer-unit-');
try {
    file_put_contents($fixture, "postmaster: test@example.test\naccounts:\n  - account: test@example.test\n    passwordHash: \"secret-marker\\ninvalid\"\n");
    invalid(fn () => TConfig::fromFile($fixture), "$fixture: accounts[0].passwordHash", 'secret-marker');
    file_put_contents($fixture, "postmaster: [\n");
    invalid(fn () => TConfig::fromFile($fixture), "Read YAML '$fixture'");
} finally {
    unlink($fixture);
}
echo "All configuration unit tests passed\n";
