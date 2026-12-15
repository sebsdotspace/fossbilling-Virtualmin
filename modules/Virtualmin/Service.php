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

    public function getPlans(int $serverId): array
    {
        $manager = $this->hosting()->getServerManager($this->server($serverId));
        if (!$manager instanceof \Server_Manager_Virtualmin || !method_exists($manager, 'listPlans')) {
            throw new BaseException('Install the matching Virtualmin server manager before importing plans.');
        }

        $imported = [];
        foreach ($this->di['em']->getRepository(ServiceHostingHp::class)->findAll() as $plan) {
            $config = $plan->getConfig();
            if (($config['virtualmin_server_id'] ?? null) === (string) $serverId && is_string($config['virtualmin_plan'] ?? null)) {
                $imported[$config['virtualmin_plan']] = $plan->getName();
            }
        }

        $plans = [];
        foreach ($manager->listPlans() as $name) {
            $plans[] = ['name' => $name, 'local_name' => $imported[$name] ?? null];
        }

        return $plans;
    }

    public function importPlan(int $serverId, string $remoteName, string $localName): int
    {
        $plans = $this->getPlans($serverId);
        $index = array_search($remoteName, array_column($plans, 'name'), true);
        if ($index === false) {
            throw new BaseException('This plan is unavailable on the selected server.');
        }
        if ($plans[$index]['local_name'] !== null) {
            throw new BaseException('This Virtualmin plan has already been imported.');
        }

        $em = $this->di['em'];

        return $em->wrapInTransaction(function () use ($em, $localName, $remoteName, $serverId): int {
            if ($em->getRepository(ServiceHostingHp::class)->findOneBy(['name' => $localName]) !== null) {
                throw new BaseException('A hosting plan with this name already exists. Choose another name.');
            }

            $id = $this->hosting()->createHp($localName, []);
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
