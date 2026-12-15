<?php

declare(strict_types=1);

use Box\Mod\Virtualmin\PlanLimits;
use FOSSBilling\Core\Exception\BaseException;

require_once dirname(__DIR__, 2) . '/modules/Virtualmin/PlanLimits.php';

it('converts Virtualmin plan sizes and applies the shared domain cap', function (): void {
    expect(PlanLimits::fromVirtualmin([
        'server_quota' => ['1.5 GiB'],
        'maximum_bw' => ['10485760'],
        'maximum_mailbox' => ['0'],
        'maximum_dbs' => ['Unlimited'],
        'maximum_doms' => ['5'],
        'maximum_realdoms' => ['Unlimited'],
        'maximum_aliasdoms' => ['2'],
    ]))->toBe([
        'quota' => '1536',
        'bandwidth' => '10',
        'max_pop' => '0',
        'max_sql' => 'unlimited',
        'max_addon' => '5',
        'max_park' => '2',
    ]);
});

it('recognizes unlimited quotas and omits limits the server did not report', function (): void {
    expect(PlanLimits::fromVirtualmin(['server_block_quota' => ['Unlimited']]))->toBe(['quota' => 'unlimited'])
        ->and(PlanLimits::fromVirtualmin(['server_block_quota' => ['1024']]))->toBe([]);
});

it('rejects malformed plan counts', function (): void {
    expect(fn () => PlanLimits::fromVirtualmin(['maximum_dbs' => ['-1']]))->toThrow(BaseException::class);
});
