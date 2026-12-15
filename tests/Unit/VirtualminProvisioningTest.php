<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/library/Server/Manager/Virtualmin.php';

it('queues Virtualmin creation and requires review before repeating an interrupted write', function (): void {
    $manager = new class([]) extends Server_Manager_Virtualmin {
        public int $attempts = 0;

        public function createAccount(Server_Account $a): bool
        {
            if (++$this->attempts === 1) {
                throw new RuntimeException('Interrupted');
            }

            return true;
        }
    };
    $account = (new Server_Account())
        ->setDomain('example.test')
        ->setUsername('example')
        ->setPackage((new Server_Package())->setName('Basic'));

    expect($manager::canResumeAccountCreation([]))->toBeTrue()
        ->and($manager::isResumableAccountCreationEnabled([]))->toBeTrue()
        ->and($manager->prepareQueuedAccountCreation($account))->toBeTrue()
        ->and($manager->requiresSavedProvisioningPassword())->toBeTrue()
        ->and($manager->attempts)->toBe(0);

    $saved = [];
    $save = static function (string $step, string $identity, ?array $context = null) use (&$saved): void {
        $saved = [$step, $identity, $context];
    };

    expect(fn () => $manager->provisionWithCheckpoint($account, null, null, $save))->toThrow(RuntimeException::class, 'Interrupted');
    [$step, $identity, $context] = $saved;
    expect($context['retry_action'])->toBe('retry')
        ->and($context['retry_token'])->not->toBeEmpty();
    expect(fn () => $manager->provisionWithCheckpoint($account, $step, $identity, $save, $context))->toThrow(Server_Exception::class);
    expect($manager->attempts)->toBe(1);

    $approved = ['retry_approved' => true];
    $account->setDomain('different.test');
    expect(fn () => $manager->provisionWithCheckpoint($account, $step, $identity, $save, $approved))->toThrow(Server_Exception::class);
    $account->setDomain('example.test');
    $manager->provisionWithCheckpoint($account, $step, $identity, $save, $approved);
    [$step, $identity, $context] = $saved;
    $manager->provisionWithCheckpoint($account, $step, $identity, $save, $context);
    expect($manager->attempts)->toBe(2);
});
