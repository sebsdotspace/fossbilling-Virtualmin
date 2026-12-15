<?php

declare(strict_types=1);

namespace Box\Mod\Virtualmin;

use FOSSBilling\Core\Exception\BaseException;

final class PlanLimits
{
    /** @return array<string, string> */
    public static function fromVirtualmin(array $values): array
    {
        $fields = [];
        foreach ($values as $key => $value) {
            $key = str_replace(' ', '_', strtolower((string) $key));
            $value = is_array($value) ? ($value[0] ?? null) : $value;
            if (is_string($value) || is_int($value) || is_float($value)) {
                $fields[$key] = trim((string) $value);
            }
        }

        // Block sizes vary. Use the formatted quota for finite sizes.
        $quota = $fields['server_quota'] ?? null;
        if ($quota === null && strtolower($fields['server_block_quota'] ?? '') === 'unlimited') {
            $quota = 'unlimited';
        }

        $total = self::count($fields['maximum_doms'] ?? null);

        return array_filter([
            'quota' => self::megabytes($quota),
            'bandwidth' => self::megabytes($fields['maximum_bw'] ?? null, true),
            'max_pop' => self::count($fields['maximum_mailbox'] ?? null),
            'max_sql' => self::count($fields['maximum_dbs'] ?? null),
            'max_addon' => self::domainLimit($fields['maximum_realdoms'] ?? null, $total),
            'max_park' => self::domainLimit($fields['maximum_aliasdoms'] ?? null, $total),
        ], static fn (?string $limit): bool => $limit !== null);
    }

    private static function count(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (strtolower($value) === 'unlimited') {
            return 'unlimited';
        }
        if (!preg_match('/^\d{1,18}$/D', $value)) {
            throw new BaseException('Virtualmin returned an invalid plan limit.');
        }

        return $value;
    }

    private static function domainLimit(?string $value, ?string $total): ?string
    {
        $limit = self::count($value);
        if ($total === null || $total === 'unlimited') {
            return $limit;
        }
        if ($limit === null || $limit === 'unlimited') {
            return $total;
        }

        return (string) min((int) $limit, (int) $total);
    }

    private static function megabytes(?string $value, bool $bytes = false): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (strtolower($value) === 'unlimited') {
            return 'unlimited';
        }
        if (!preg_match('/^(\d{1,18}(?:\.\d+)?)\s*(bytes?|[kmgtp]i?b?|b)?$/iD', $value, $matches)) {
            throw new BaseException('Virtualmin returned an invalid plan size.');
        }

        $unit = strtolower($matches[2] ?? '');
        if ($unit === '' && !$bytes) {
            return null;
        }
        $power = match ($unit[0] ?? 'b') {
            'k' => -1,
            'm' => 0,
            'g' => 1,
            't' => 2,
            'p' => 3,
            default => -2,
        };

        return (string) round((float) $matches[1] * (1024 ** $power), 6);
    }
}
