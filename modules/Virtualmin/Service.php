<?php

declare(strict_types=1);

namespace Box\Mod\Virtualmin;

use Box\Mod\Servicehosting\Entity\ServiceHostingHp;
use Box\Mod\Servicehosting\Entity\ServiceHostingServer;
use Box\Mod\Servicehosting\Service as HostingService;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Exception\BaseException;
use Pimple\Container;

class Service implements InjectionAwareInterface
{
    private ?Container $di = null;

    public function setDi(Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Container
    {
        return $this->di;
    }

    public function getServers(): array
    {
        $servers = $this->di['em']->getRepository(ServiceHostingServer::class)->findBy(
            ['manager' => 'Virtualmin', 'active' => true],
            ['name' => 'ASC']
        );

        $pairs = [];
        foreach ($servers as $server) {
            $pairs[$server->getId()] = $server->getName();
        }

        return $pairs;
    }

    private function hosting(): HostingService
    {
        return $this->di['mod_service']('servicehosting');
    }

    private function server(int $serverId): ServiceHostingServer
    {
        $server = $this->di['em']->find(ServiceHostingServer::class, $serverId);
        if (!$server instanceof ServiceHostingServer || !$server->isActive() || $server->getManager() !== 'Virtualmin') {
            throw new BaseException('Select an active Virtualmin server.');
        }

        return $server;
    }

    public function getTlsMode(int $serverId): string
    {
        $mode = $this->server($serverId)->getConfig()['virtualmin_tls_mode'] ?? null;

        return $mode === 'accept_any' ? 'accept_any' : 'strict';
    }

    public function saveTlsMode(int $serverId, string $mode): bool
    {
        if (!in_array($mode, ['strict', 'accept_any'], true)) {
            throw new BaseException('Invalid TLS verification mode.');
        }

        $server = $this->server($serverId);
        $config = $server->getConfig() ?? [];
        $config['virtualmin_tls_mode'] = $mode;
        $server->setConfig($config);
        $this->di['em']->flush();

        return true;
    }

    private function manager(int $serverId): \Server_Manager_Virtualmin
    {
        $manager = $this->hosting()->getServerManager($this->server($serverId));
        if (!$manager instanceof \Server_Manager_Virtualmin || !method_exists($manager, 'listPlanDetails')) {
            throw new BaseException('Install the matching Virtualmin server manager before importing plans.');
        }

        return $manager;
    }

    private function importedPlans(int $serverId): array
    {
        $imported = [];
        foreach ($this->di['em']->getRepository(ServiceHostingHp::class)->findAll() as $plan) {
            $config = $plan->getConfig();
            if (($config['virtualmin_server_id'] ?? null) === (string) $serverId && is_string($config['virtualmin_plan'] ?? null)) {
                $imported[$config['virtualmin_plan']] = $plan;
            }
        }

        return $imported;
    }

    public function getPlans(int $serverId): array
    {
        $imported = $this->importedPlans($serverId);
        $plans = [];
        foreach ($this->manager($serverId)->listPlans() as $name) {
            $local = $imported[$name] ?? null;
            $plans[] = ['name' => $name, 'local_name' => $local?->getName(), 'local_id' => $local?->getId()];
        }

        return $plans;
    }

    private function limits(int $serverId, string $remoteName): array
    {
        foreach ($this->manager($serverId)->listPlanDetails() as $remote) {
            if ($remote['name'] === $remoteName) {
                $limits = PlanLimits::fromVirtualmin($remote['values']);
                if ($limits === []) {
                    throw new BaseException('Virtualmin returned no recognizable limits for this plan.');
                }

                return $limits;
            }
        }

        throw new BaseException('This plan is unavailable on the selected server.');
    }

    public function refreshLimits(int $serverId, int $planId): bool
    {
        $plan = $this->di['em']->find(ServiceHostingHp::class, $planId);
        $config = $plan?->getConfig();
        if (!$plan instanceof ServiceHostingHp || ($config['virtualmin_server_id'] ?? null) !== (string) $serverId
            || !is_string($config['virtualmin_plan'] ?? null)) {
            throw new BaseException('This plan is not linked to the selected Virtualmin server.');
        }

        $limits = $this->limits($serverId, $config['virtualmin_plan']);

        return $this->hosting()->updateHp($plan, $limits);
    }

    public function importPlan(int $serverId, string $remoteName, string $localName): int
    {
        $limits = $this->limits($serverId, $remoteName);
        $em = $this->di['em'];

        return $em->wrapInTransaction(function () use ($em, $localName, $remoteName, $serverId, $limits): int {
            if (isset($this->importedPlans($serverId)[$remoteName])) {
                throw new BaseException('This Virtualmin plan has already been imported.');
            }

            if ($em->getRepository(ServiceHostingHp::class)->findOneBy(['name' => $localName]) !== null) {
                throw new BaseException('A hosting plan with this name already exists. Choose another name.');
            }

            $id = $this->hosting()->createHp($localName, $limits + array_fill_keys([
                'quota', 'bandwidth', 'max_addon', 'max_park', 'max_sub', 'max_ftp', 'max_pop', 'max_sql',
            ], ''));
            $plan = $id === null ? null : $em->find(ServiceHostingHp::class, $id);
            if (!$plan instanceof ServiceHostingHp) {
                throw new BaseException('Could not create the hosting plan.');
            }

            $plan->setConfig([
                'virtualmin_server_id' => (string) $serverId,
                'virtualmin_plan' => $remoteName,
            ]);

            return $id;
        });
    }
}
