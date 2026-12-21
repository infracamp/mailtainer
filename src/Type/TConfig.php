<?php


namespace Infracamp\Mailtainer\Type;


class TConfig
{

    /**
     * @var string
     */
    public $postmaster;

    /**
     * @var TAccount[]
     */
    public $accounts = [];


    private ?TSpamFilter $_spamFilter = null;

    public static function fromFile(string $file): self
    {
        try {
            $raw = phore_file($file)->get_yaml();
        } catch (\Throwable $e) {
            // YAML parser errors can contain the source line (including password hashes).
            $line = '';
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if (method_exists($cause, 'getParsedLine') && $cause->getParsedLine() > 0) {
                    $line = ':' . $cause->getParsedLine();
                    break;
                }
                if (preg_match('/\bat line (\d+)\b/i', $cause->getMessage(), $m)) {
                    $line = ':' . $m[1];
                }
            }
            throw new \RuntimeException(
                "Read YAML '$file'$line failed (" . get_class($e) . '); check file access and YAML syntax',
                0,
                $e
            );
        }
        if (!is_array($raw)) {
            throw new \InvalidArgumentException("$file: expected a YAML mapping");
        }

        $spam = TSpamFilter::fromYaml(
            array_key_exists('spam_filter', $raw) ? $raw['spam_filter'] : [],
            $file
        );
        unset($raw['spam_filter']);
        self::validateAccounts($raw, $file);
        try {
            $config = phore_hydrate($raw, self::class);
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                "Read configuration '$file' failed during account hydration (" . get_class($e) . ')',
                0,
                $e
            );
        }
        if (!$config instanceof self) {
            throw new \InvalidArgumentException("$file: invalid mail configuration");
        }
        $config->_spamFilter = $spam;
        return $config;
    }

    public function getSpamFilter(): TSpamFilter
    {
        return $this->_spamFilter ?? new TSpamFilter();
    }

    private static function validateAccounts(array $raw, string $file): void
    {
        if (!is_string($raw['postmaster'] ?? null) || preg_match('/[\r\n]/', $raw['postmaster'])) {
            throw new \InvalidArgumentException("$file: postmaster: expected a mail address");
        }
        $accounts = $raw['accounts'] ?? [];
        if (!is_array($accounts) || array_values($accounts) !== $accounts) {
            throw new \InvalidArgumentException("$file: accounts: expected a list");
        }
        foreach ($accounts as $i => $account) {
            $at = "$file: accounts[$i]";
            if (!is_array($account)) {
                throw new \InvalidArgumentException("$at: expected a mapping");
            }
            self::validateAddress($account['account'] ?? null, "$at.account", false);
            if (!is_string($account['passwordHash'] ?? null) || $account['passwordHash'] === ''
                || preg_match('/[\r\n]/', $account['passwordHash'])
            ) {
                throw new \InvalidArgumentException("$at.passwordHash: expected a nonempty hash; value=[REDACTED], type=" . get_debug_type($account['passwordHash'] ?? null));
            }
            $aliases = $account['aliases'] ?? [];
            if (!is_array($aliases) || array_values($aliases) !== $aliases) {
                throw new \InvalidArgumentException("$at.aliases: expected a list");
            }
            foreach ($aliases as $j => $alias) {
                self::validateAddress($alias, "$at.aliases[$j]", true);
            }
        }
    }

    private static function validateAddress(mixed $address, string $at, bool $allowCatchAll): void
    {
        if (!is_string($address) || substr_count($address, '@') !== 1
            || preg_match('/[\r\n\t ]/', $address)
        ) {
            throw new \InvalidArgumentException("$at: expected an address with one @; type=" . get_debug_type($address));
        }
        [$local, $domain] = explode('@', $address, 2);
        if ((!$allowCatchAll && $local === '')
            || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        ) {
            throw new \InvalidArgumentException("$at: invalid local part or DNS domain; domain=" . (preg_match('/^[a-zA-Z0-9.-]{1,253}$/D', $domain) ? $domain : '[REDACTED]'));
        }
    }

    public function getAllMailDomains() : array
    {
        $allDomains = [];
        foreach ($this->accounts as $account) {
            [$name, $domain] = explode("@", $account->account);
            $allDomains[strtolower(trim($domain))] = true;

            foreach ($account->aliases as $alias) {
                [$name, $domain] = explode("@", $alias);
                $allDomains[strtolower(trim($domain))] = true;
            }
        }
        $allDomains= array_keys($allDomains);
        asort($allDomains);
        return $allDomains;
    }

}
