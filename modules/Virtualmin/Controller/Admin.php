<?php

declare(strict_types=1);

namespace Box\Mod\Virtualmin\Controller;

use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Http\App;
use Pimple\Container;

class Admin implements InjectionAwareInterface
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

    public function fetchNavigation(): array
    {
        return [
            'subpages' => [
                [
                    'location' => 'extensions',
                    'index' => 141,
                    'label' => __trans('Virtualmin Plans'),
                    'uri' => $this->di['url']->adminLink('virtualmin'),
                    'class' => '',
                ],
            ],
        ];
    }

    public function register(App &$app): void
    {
        $app->get('/virtualmin', 'get_index', null, static::class);
    }

    public function get_index(App $app): string
    {
        $this->di['is_admin_logged'];

        $api = $this->di['api_admin'];
        $servers = $api->virtualmin_server_get_pairs();
        $query = $app->getRequest()->query->all();
        $selected = $query['server_id'] ?? ($servers ? (string) array_key_first($servers) : null);
        $load = isset($query['server_id']) && ($query['load'] ?? null) === '1';
        $plans = [];
        $tlsMode = 'strict';
        $error = null;
        if ($selected !== null) {
            if (!is_string($selected) || !isset($servers[$selected])) {
                $selected = null;
                $error = __trans('Select an active Virtualmin server.');
            } else {
                try {
                    $tlsMode = $api->virtualmin_tls_mode_get(['server_id' => $selected]);
                    if ($load) {
                        $plans = $api->virtualmin_plan_get_list(['server_id' => $selected]);
                    }
                } catch (\Server_Exception $exception) {
                    $error = $exception->getMessage();
                } catch (\FOSSBilling\Core\Exception\BaseException) {
                    $error = __trans('Could not load plans. Check the selected server and Virtualmin adapter.');
                }
            }
        }

        return $app->render('mod_virtualmin_index', [
            'servers' => $servers,
            'selected' => $selected,
            'plans' => $plans,
            'plans_loaded' => $load,
            'tls_mode' => $tlsMode,
            'plan_error' => $error,
        ]);
    }
}
