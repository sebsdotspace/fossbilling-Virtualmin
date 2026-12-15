<?php

declare(strict_types=1);

namespace Box\Mod\Virtualmin\Api;

use Box\Mod\Virtualmin\Service;
use FOSSBilling\Core\Api\AbstractApi;
use FOSSBilling\Core\Exception\BaseException;

class Admin extends AbstractApi
{
    private function planService(): Service
    {
        $this->checkPermissions('servicehosting', 'manage_servers');
        $this->checkPermissions('servicehosting', 'manage_plans');

        return $this->getService();
    }

    private function serverId(array $data): int
    {
        $id = filter_var($data['server_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new BaseException('Invalid server ID.');
        }

        return $id;
    }

    public function server_get_pairs(array $data = []): array
    {
        return $this->planService()->getServers();
    }

    public function tls_mode_get(array $data): string
    {
        return $this->planService()->getTlsMode($this->serverId($data));
    }

    public function tls_mode_update(array $data): bool
    {
        $service = $this->planService();
        if (!is_string($data['mode'] ?? null)) {
            throw new BaseException('Select a TLS verification mode.');
        }

        return $service->saveTlsMode($this->serverId($data), $data['mode']);
    }

    public function plan_get_list(array $data): array
    {
        return $this->planService()->getPlans($this->serverId($data));
    }

    public function plan_refresh_limits(array $data): bool
    {
        $service = $this->planService();
        $id = filter_var($data['plan_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new BaseException('Invalid hosting plan ID.');
        }

        return $service->refreshLimits($this->serverId($data), $id);
    }

    public function plan_import(array $data): int
    {
        $service = $this->planService();
        $remote = $data['remote_name'] ?? null;
        if (!is_string($remote) || trim($remote) === '') {
            throw new BaseException('Select a Virtualmin plan.');
        }

        $name = $data['name'] ?? $remote;
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 255 || preg_match('/[[:cntrl:]]/', $name)) {
            throw new BaseException('Invalid hosting plan name.');
        }

        return $service->importPlan($this->serverId($data), $remote, trim($name));
    }
}
