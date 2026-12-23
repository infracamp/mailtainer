<?php

namespace Infracamp\Mailtainer\Type;

use InvalidArgumentException;

class TSpamFilter
{
    public bool $enabled = true;
    public bool $greylisting = false;
    public bool $autoLearn = true;
    public array $trustedRelays = [];
    public array $exceptions = [];

    public static function fromYaml(mixed $value, string $file): self
    {
        $at = "$file: spam_filter";
        $value = self::mapping($value, ['enabled', 'greylisting', 'auto_learn', 'trusted_relays', 'exceptions'], $at);

        $config = new self();
        $config->enabled = self::boolean($value, 'enabled', true, $at);
        $config->greylisting = self::boolean($value, 'greylisting', false, $at);
        $config->autoLearn = self::boolean($value, 'auto_learn', true, $at);
        $ips = [];
        foreach (self::listing($value, 'trusted_relays', $at) as $i => $entry) {
            $key = "$at.trusted_relays[$i]";
            $entry = self::mapping($entry, ['name', 'ip', 'check_original_sender_ip'], $key);
            $name = isset($entry['name']) ? self::hostname($entry['name'], "$key.name") : null;
            $ip = $entry['ip'] ?? null;
            if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                throw new InvalidArgumentException("$key.ip: expected one IPv4 or IPv6 address; value=" . self::describeValue($ip));
            }
            $ip = inet_ntop(inet_pton($ip));
            if ($ip === '::' || $ip === '::1' || $ip === '0.0.0.0'
                || str_starts_with($ip, '127.') || str_starts_with($ip, '::ffff:127.')
            ) {
                throw new InvalidArgumentException("$key.ip: loopback/unspecified IP is not a trusted relay; value=$ip");
            }
            if (isset($ips[$ip])) {
                throw new InvalidArgumentException("$key: duplicate relay IP; ip=$ip");
            }
            $ips[$ip] = true;
            $config->trustedRelays[] = [
                'name' => $name,
                'ip' => $ip,
                'check_original_sender_ip' => self::boolean($entry, 'check_original_sender_ip', true, $key),
            ];
        }

        $names = [];
        $users = [];
        $domains = [];
        $senders = [];
        foreach (self::listing($value, 'exceptions', $at) as $i => $entry) {
            $key = "$at.exceptions[$i]";
            $entry = self::mapping($entry, ['name', 'match', 'disable_checks', 'score_adjustment'], $key);
            $name = $entry['name'] ?? null;
            if (!is_string($name) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/D', $name)) {
                throw new InvalidArgumentException("$key.name: expected a unique identifier");
            }
            if (isset($names[strtolower($name)])) {
                throw new InvalidArgumentException("$key.name: duplicate exception name '$name'");
            }
            $names[strtolower($name)] = true;
            $match = self::mapping(
                $entry['match'] ?? null,
                ['smtp_user', 'sender_email', 'sender_domain', 'dmarc'],
                "$key.match"
            );

            // Deaktivieren von Checks ausschließlich für einen authentifizierten SMTP-User.
            if (array_key_exists('smtp_user', $match)) {
                $user = $match['smtp_user'];
                if (count($match) !== 1 || !is_string($user)
                    || !filter_var($user, FILTER_VALIDATE_EMAIL)
                    || !preg_match('/^[a-zA-Z0-9._%+!-]+@[a-zA-Z0-9.-]+$/D', $user)
                    || array_key_exists('score_adjustment', $entry)
                ) {
                    throw new InvalidArgumentException(
                        "$key.match: expected one exact smtp_user and disable_checks only"
                    );
                }
                $user = strtolower($user);
                if (isset($users[$user])) {
                    throw new InvalidArgumentException("$key.match.smtp_user: duplicate user '$user'");
                }
                $users[$user] = true;
                $checks = self::listing($entry, 'disable_checks', $key);
                foreach ($checks as $j => $check) {
                    if (!in_array($check, ['spf', 'greylisting', 'ip_reputation'], true)) {
                        throw new InvalidArgumentException(
                            "$key.disable_checks[$j]: expected spf, greylisting or ip_reputation; value=" . self::describeValue($check)
                        );
                    }
                }
                if ($checks === []) {
                    throw new InvalidArgumentException("$key.disable_checks: expected at least one check");
                }
                $config->exceptions[] = [
                    'name' => $name, 'smtp_user' => $user, 'disable_checks' => array_values(array_unique($checks)),
                ];
                continue;
            }

            // Nur die Spam-Markierung ausnehmen. From belegt keine Identität.
            if (array_key_exists('sender_email', $match)) {
                $sender = $match['sender_email'];
                if (count($match) !== 1 || !is_string($sender)
                    || !filter_var($sender, FILTER_VALIDATE_EMAIL)
                    || !preg_match('/^[a-zA-Z0-9._%+!-]+@[a-zA-Z0-9.-]+$/D', $sender)
                    || array_key_exists('disable_checks', $entry)
                    || array_key_exists('score_adjustment', $entry)
                ) {
                    throw new InvalidArgumentException("$key.match: expected one exact sender_email only");
                }
                $sender = strtolower($sender);
                if (isset($senders[$sender])) {
                    throw new InvalidArgumentException("$key.match.sender_email: duplicate address");
                }
                $senders[$sender] = true;
                $config->exceptions[] = ['name' => $name, 'sender_email' => $sender];
                continue;
            }

            // Domainweite Rabatte erfordern weiterhin einen DMARC-Pass.
            $domain = self::hostname($match['sender_domain'] ?? null, "$key.match.sender_domain");
            if (count($match) !== 2 || ($match['dmarc'] ?? null) !== 'pass'
                || array_key_exists('disable_checks', $entry)
            ) {
                throw new InvalidArgumentException(
                    "$key.match: sender_domain requires dmarc: pass and score_adjustment only"
                );
            }
            if (isset($domains[$domain])) {
                throw new InvalidArgumentException("$key.match.sender_domain: duplicate domain '$domain'");
            }
            $domains[$domain] = true;
            $score = $entry['score_adjustment'] ?? null;
            if ((!is_int($score) && !is_float($score)) || !is_finite((float) $score)
                || $score < -10 || $score >= 0
            ) {
                throw new InvalidArgumentException("$key.score_adjustment: expected a negative score in [-10, 0); value=" . self::describeValue($score));
            }
            $config->exceptions[] = [
                'name' => $name, 'sender_domain' => $domain, 'score_adjustment' => (float) $score,
            ];
        }
        return $config;
    }

    private static function mapping(mixed $value, array $allowed, string $at): array
    {
        if (!is_array($value) || ($value !== [] && array_values($value) === $value)) {
            throw new InvalidArgumentException("$at: expected a mapping");
        }
        foreach (array_keys($value) as $key) {
            if (!in_array($key, $allowed, true)) {
                $label = is_string($key) && preg_match('/^[a-zA-Z0-9_.-]+$/D', $key) ? $key : '[invalid key]';
                throw new InvalidArgumentException("$at.$label: unknown configuration key");
            }
        }
        return $value;
    }

    private static function listing(array $value, string $key, string $at): array
    {
        $list = array_key_exists($key, $value) ? $value[$key] : [];
        if (!is_array($list) || array_values($list) !== $list) {
            throw new InvalidArgumentException("$at.$key: expected a list");
        }
        return $list;
    }

    private static function boolean(array $value, string $key, bool $default, string $at): bool
    {
        $flag = array_key_exists($key, $value) ? $value[$key] : $default;
        if (!is_bool($flag)) {
            throw new InvalidArgumentException("$at.$key: expected true or false; value=" . self::describeValue($flag));
        }
        return $flag;
    }

    // Nur harmlose, klar erkennbare Werte ausgeben; beliebige Strings können Secrets enthalten.
    private static function describeValue(mixed $value): string
    {
        if (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
            return var_export($value, true);
        }
        if (is_string($value) && (preg_match('/^[0-9a-fA-F:.]{1,64}$/D', $value)
            || in_array($value, ['true', 'false', 'yes', 'no', 'on', 'off', 'reject', 'pass', 'clamav'], true))) {
            return json_encode($value, JSON_THROW_ON_ERROR);
        }
        return is_string($value) ? '[REDACTED string, length=' . strlen($value) . ']' : get_debug_type($value);
    }

    private static function hostname(mixed $value, string $at): string
    {
        if (!is_string($value) || !filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || filter_var($value, FILTER_VALIDATE_IP) !== false
        ) {
            throw new InvalidArgumentException("$at: expected a DNS hostname without wildcard; value=" . self::describeValue($value));
        }
        return strtolower(rtrim($value, '.'));
    }
}
