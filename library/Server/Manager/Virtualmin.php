<?php

/**
 * Copyright 2022-2023 FOSSBilling
 * Copyright 2011-2021 BoxBilling, Inc.
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

if (interface_exists(Server_ProvisioningCheckpointInterface::class)) {
    abstract class Server_VirtualminManager extends Server_Manager implements Server_ProvisioningCheckpointInterface
    {
    }
} else {
    // Older cores load the same adapter without a provisioning queue.
    class_alias(Server_Manager::class, 'Server_VirtualminManager');
}

class Server_Manager_Virtualmin extends Server_VirtualminManager
{
    public function init(): void
    {
        if (empty($this->_config['port'])) {
            $this->_config['port'] = 10000;
        }
    }

    public static function getForm(): array
    {
        return [
            'label' => 'Virtualmin',
        ];
    }

    public function getLoginUrl(?Server_Account $account = null): string
    {
        if ($this->_config['secure']) {
            return 'https://' . $this->_config['host'] . ':' . $this->_config['port'] . '/';
        }

        return 'http://' . $this->_config['host'] . ':' . $this->_config['port'] . '/';
    }

    public function getResellerLoginUrl(?Server_Account $account = null): string
    {
        return $this->getLoginUrl();
    }

    public function testConnection(): bool
    {
        $result = $this->_makeRequest('list-commands');

        if (isset($result['status']) && $result['status'] == 'success') {
            return true;
        }

        throw new Server_Exception('Failed to connect to the :type: server. Please verify your credentials and configuration', [':type:' => 'Virtualmin']);
    }

    /**
     * @return list<string>
     */
    public function listPlans(): array
    {
        return array_column($this->listPlanDetails(), 'name');
    }

    /** @return list<array{name: string, values: array}> */
    public function listPlanDetails(): array
    {
        if (empty($this->_config['secure'])) {
            throw new Server_Exception('Enable HTTPS on the Virtualmin server before listing plans.');
        }

        $request = curl_init($this->_getUrl() . '?program=list-plans&multiline=&json=1');
        if ($request === false) {
            throw new Server_Exception('Could not initialize the Virtualmin request.');
        }

        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FAILONERROR => true,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $this->_config['username'] . ':' . $this->_config['password'],
        ]);
        $body = $this->executeRequest($request);
        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        if ($status >= 300) {
            $message = match ($status) {
                401 => 'Virtualmin rejected the configured credentials.',
                403 => 'Virtualmin denied access. Check API permissions and allowed IP addresses.',
                404 => 'Virtualmin API endpoint not found. Check the hostname and port.',
                default => 'Virtualmin returned an unexpected HTTP response.',
            };

            throw new Server_Exception($message . ' (HTTP ' . $status . ')');
        }
        if (!is_string($body)) {
            $code = curl_errno($request);
            // Use a fixed description instead of exposing request details or remote output.
            $message = match ($code) {
                CURLE_COULDNT_RESOLVE_HOST => 'Could not resolve the Virtualmin hostname.',
                CURLE_COULDNT_CONNECT => 'Could not connect to Virtualmin. Check the hostname and port.',
                CURLE_OPERATION_TIMEDOUT => 'The Virtualmin request timed out.',
                CURLE_SSL_CONNECT_ERROR => 'TLS negotiation failed. Check the HTTPS port.',
                CURLE_SSL_CACERT => 'TLS certificate verification failed. Check the server hostname, certificate expiry and issuer trust.',
                default => curl_strerror($code) ?: 'Virtualmin connection failed.',
            };

            throw new Server_Exception($message . ' (cURL ' . $code . ')');
        }

        $response = json_decode($body, true);
        if (($response['status'] ?? null) === 'failure') {
            throw new Server_Exception($this->planError($response));
        }
        if (($response['status'] ?? null) !== 'success' || !is_array($response['data'] ?? null)) {
            throw new Server_Exception('Invalid Virtualmin plan list response.');
        }

        $plans = [];
        foreach ($response['data'] as $row) {
            // The top-level name is the plan ID in multiline output.
            $name = $row['values']['name'] ?? null;
            if (is_array($name)) {
                $name = $name[0] ?? null;
            }
            if (!is_string($name) || trim($name) === '' || preg_match('/[[:cntrl:]]/', $name)) {
                throw new Server_Exception('Invalid Virtualmin plan name.');
            }
            $plans[$name] = ['name' => $name, 'values' => $row['values']];
        }

        return array_values($plans);
    }

    private function planError(array $response): string
    {
        foreach (['error', 'full_error', 'output'] as $field) {
            $value = $response[$field] ?? null;
            if (!is_string($value)) {
                continue;
            }

            // Show only the first diagnostic line, never command usage or request details.
            $line = trim(strip_tags(explode("\n", trim($value), 2)[0]));
            foreach (['username', 'password', 'accesshash'] as $key) {
                $secret = (string) ($this->_config[$key] ?? '');
                if ($secret !== '') {
                    $line = str_replace([$secret, rawurlencode($secret), urlencode($secret)], '[redacted]', $line);
                }
            }
            if ($line === '' || preg_match('~[[:cntrl:]]|://|authorization|(?:password|token|secret|api[_-]?key)\s*[:=]|--pass\b~i', $line)) {
                continue;
            }

            return 'Virtualmin list-plans: ' . mb_substr($line, 0, 240);
        }

        return 'Virtualmin rejected list-plans without a usable error message.';
    }

    private function executeRequest(CurlHandle $request): string|false
    {
        $acceptAny = ($this->_config['config']['virtualmin_tls_mode'] ?? 'strict') === 'accept_any';
        if ($acceptAny && !empty($this->_config['secure'])) {
            curl_setopt_array($request, [
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);
        }

        $result = curl_exec($request);
        if (!$acceptAny && $result === false && curl_errno($request) === CURLE_SSL_CACERT && !empty($this->_config['secure'])) {
            $bundle = $this->certificateBundle($request);
            if ($bundle !== null) {
                if (!curl_setopt_array($request, [
                    CURLOPT_CAINFO_BLOB => $bundle,
                    CURLOPT_SSL_OPTIONS => CURLSSLOPT_NO_PARTIALCHAIN,
                    CURLOPT_FRESH_CONNECT => true,
                ])) {
                    throw new Server_Exception('Unable to configure certificate verification.');
                }

                // The initial TLS handshake failed before any HTTP request was sent.
                $result = curl_exec($request);
            }
        }

        return is_string($result) ? $result : false;
    }

    private function certificateBundle(CurlHandle $request): ?string
    {
        // Inspect only the TLS handshake. Never attach credentials or send HTTP on this handle.
        $probe = curl_init($this->_getUrl());
        if (!$probe || !curl_setopt_array($probe, [
            CURLOPT_CONNECT_ONLY => true,
            CURLOPT_CERTINFO => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]) || curl_exec($probe) === false) {
            return null;
        }

        $pem = curl_getinfo($probe, CURLINFO_CERTINFO)[0]['Cert'] ?? null;
        if (!is_string($pem)) {
            return null;
        }

        $leaf = openssl_x509_read($pem);
        if (!$leaf) {
            return null;
        }

        $info = openssl_x509_parse($leaf);
        if (!$info || $info['validFrom_time_t'] > time() || $info['validTo_time_t'] < time()) {
            return null;
        }
        if ($info['subject'] === $info['issuer']) {
            return null;
        }

        $file = defined('CURLINFO_CAINFO') ? curl_getinfo($request, CURLINFO_CAINFO) : null;
        $file = ini_get('curl.cainfo') ?: ($file ?: openssl_get_cert_locations()['default_cert_file']);
        if (!is_string($file) || !is_readable($file)) {
            return null;
        }

        $bundle = file_get_contents($file);
        if ($bundle === false) {
            return null;
        }

        $child = $leaf;
        // Only add intermediates once the chain reaches a locally trusted issuer.
        for ($depth = 0; $depth < 3; ++$depth) {
            $parent = $this->issuerCertificate($child);
            if (!$parent || openssl_x509_verify($child, $parent) !== 1 || openssl_x509_verify($parent, $parent) === 1) {
                return null;
            }

            $details = openssl_x509_parse($parent);
            if (!$details || !str_contains($details['extensions']['basicConstraints'] ?? '', 'CA:TRUE')
                || !openssl_x509_export($parent, $canonical)) {
                return null;
            }

            $bundle .= "\n" . $canonical;
            if (openssl_x509_checkpurpose($parent, X509_PURPOSE_ANY, [$file]) === true) {
                return $bundle;
            }
            $child = $parent;
        }

        return null;
    }

    private function issuerCertificate(OpenSSLCertificate $child): ?OpenSSLCertificate
    {
        $access = openssl_x509_parse($child)['extensions']['authorityInfoAccess'] ?? '';
        if (!preg_match('~CA Issuers - URI:(https?)://([a-z0-9.-]+)(/[^\s#]*)~i', $access, $parts)) {
            return null;
        }

        // Treat the AIA URL as untrusted. Rebuild it with a DNS name and a standard port only.
        [, $scheme, $host, $path] = $parts;
        if (strlen($path) > 2048 || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.[a-z]{2,}$/iD', $host) || str_contains($path, '\\')) {
            return null;
        }

        $url = strtolower($scheme) . '://' . $host . $path;
        $key = 'virtualmin.issuer.' . hash('sha256', $url);
        $cache = function_exists('apcu_enabled') && apcu_enabled();
        $pem = $cache ? apcu_fetch($key) : false;
        if (is_string($pem)) {
            $cached = openssl_x509_read($pem);
            if ($cached && openssl_x509_verify($child, $cached) === 1) {
                return $cached;
            }
        }

        // Pin the checked public address so a second DNS lookup cannot reach a private host.
        $ip = gethostbyname($host);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) || (int) $ip >= 224) {
            return null;
        }

        $port = strtolower($scheme) === 'https' ? 443 : 80;
        $download = curl_init($url);
        if (!$download || !curl_setopt_array($download, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROXY => '',
            CURLOPT_RESOLVE => ["$host:$port:$ip"],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_FAILONERROR => true,
            CURLOPT_MAXFILESIZE => 32768,
        ])) {
            return null;
        }

        $bytes = curl_exec($download);
        if (!is_string($bytes) || strlen($bytes) > 32768 || curl_getinfo($download, CURLINFO_RESPONSE_CODE) !== 200) {
            return null;
        }

        $pem = str_starts_with($bytes, '-----BEGIN CERTIFICATE-----') ? $bytes
            : "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($bytes), 64, "\n") . "-----END CERTIFICATE-----\n";
        $parent = openssl_x509_read($pem);
        if (!$parent || openssl_x509_verify($child, $parent) !== 1) {
            return null;
        }

        if ($cache) {
            apcu_store($key, $pem, 86400);
        }

        return $parent;
    }

    public function synchronizeAccount(Server_Account $a)
    {
        $this->getLog()->info('Synchronizing account with server ' . $a->getUsername());

        return $a;
    }

    public static function supportsResumableAccountCreation(): bool
    {
        return is_subclass_of(static::class, Server_ProvisioningCheckpointInterface::class);
    }

    public function prepareAccountCreation(Server_Account $account): bool
    {
        if (trim((string) $account->getUsername()) === '' || trim((string) $account->getDomain()) === '') {
            throw new Server_Exception('A username and domain are required for Virtualmin provisioning.');
        }
        if (!$account->getReseller()) {
            $this->planName($account->getPackage());
        }

        return true;
    }

    public function requiresSavedProvisioningPassword(): bool
    {
        return true;
    }

    public function provisionWithCheckpoint(Server_Account $account, ?string $step, ?string $identity, Closure $checkpoint, ?array $context = null): void
    {
        $target = hash('sha256', json_encode([
            $account->getDomain(),
            $account->getUsername(),
            (bool) $account->getReseller(),
            $account->getReseller() ? null : $this->planName($account->getPackage()),
        ], JSON_THROW_ON_ERROR));

        // Core reserves the username at "create" before handing off to the adapter.
        if ($step !== null && $step !== 'create') {
            if ($identity !== $target) {
                throw new Server_Exception('The Virtualmin provisioning target changed. Review the original hosting order.');
            }
            if ($step === 'virtualmin_created') {
                return;
            }
            if ($step !== 'virtualmin_pending' || ($context['retry_approved'] ?? false) !== true) {
                throw new Server_Exception('Check that the previous Virtualmin request has finished and the account is absent before approving a retry.');
            }
        }

        // A timeout can leave a working domain. Never replay the write without staff approval.
        $checkpoint('virtualmin_pending', $target, [
            'retry_token' => bin2hex(random_bytes(32)),
            'retry_action' => 'retry',
        ]);
        if (!$this->createAccount($account)) {
            throw new Server_Exception('Virtualmin did not create the hosting account.');
        }
        $checkpoint('virtualmin_created', $target, []);
    }

    public function createAccount(Server_Account $a): bool
    {
        return $a->getReseller() ? $this->_createReseller($a) : $this->_createUser($a);
    }

    public function suspendAccount(Server_Account $a): bool
    {
        if ($a->getReseller()) {
            throw new Server_Exception('Virtualmin can\'t suspend/unsuspend reseller\'s account');
        }
        if (!$this->_suspendUser($a)) {
            return false;
        }

        return true;
    }

    public function unsuspendAccount(Server_Account $a)
    {
        if ($a->getReseller()) {
            throw new Server_Exception('Virtualmin can\'t suspend/unsuspend reseller\'s account');
        }

        return $this->_unsuspendUser($a);
    }

    public function cancelAccount(Server_Account $a): bool
    {
        if ($a->getReseller()) {
            if (!$this->_cancelReseller($a)) {
                return false;
            }
        } else {
            if (!$this->_cancelUser($a)) {
                return false;
            }
        }

        return true;
    }

    public function changeAccountPackage(Server_Account $a, Server_Package $p): bool
    {
        if ($a->getReseller()) {
            return $this->_modifyReseller($a);
        }

        $response = $this->_makeRequest('modify-domain', [
            'domain' => $a->getDomain(),
            'apply-plan' => $this->planName($p),
            'plan-features' => '',
        ]);

        if (($response['status'] ?? null) !== 'success') {
            throw new Server_Exception('Virtualmin could not apply the selected hosting plan.');
        }

        return true;
    }

    private function planName(Server_Package $package): string
    {
        $name = $package->getCustomValue('virtualmin_plan') ?? $package->getName();
        if ($name === null || trim($name) === '' || preg_match('/[[:cntrl:]]/', $name)) {
            throw new Server_Exception('A valid Virtualmin hosting plan name is required.');
        }

        return $name;
    }

    public function changeAccountPassword(Server_Account $a, string $newPassword): bool
    {
        if ($a->getReseller()) {
            if (!$this->_changeResellerPassword($a, $this->_encodePassword($newPassword))) {
                return false;
            }
        } else {
            if (!$this->_changeUserPassword($a, $this->_encodePassword($newPassword))) {
                return false;
            }
        }

        return true;
    }

    public function changeAccountUsername(Server_Account $a, string $new): never
    {
        throw new Server_Exception(':type: does not support :action:', [':type:' => 'Virtualmin', ':action:' => __trans('changing the account IP')]);
    }

    public function changeAccountDomain(Server_Account $a, string $new): never
    {
        throw new Server_Exception(':type: does not support :action:', [':type:' => 'Virtualmin', ':action:' => __trans('changing the account IP')]);
    }

    public function changeAccountIp(Server_Account $a, string $new): never
    {
        throw new Server_Exception(':type: does not support :action:', [':type:' => 'Virtualmin', ':action:' => __trans('changing the account IP')]);
    }

    /**
     * Makes request to virtualmin server.
     *
     * @param string $command
     * @param array  $params
     * @param string $format
     *
     * @return array
     */
    private function _makeRequest($command, $params = [], $format = 'json')
    {
        $url = $this->_getUrl();
        $ch = curl_init();
        if (isset($params['plan']) || isset($params['apply-plan'])) {
            // Encode names and credentials once, preserving empty Virtualmin flags.
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(['program' => $command, $format => 1] + $params, '', '&', PHP_QUERY_RFC3986));
        } else {
            $url .= '?program=' . $command . '&' . $format . '=1';
            $numbers = str_split('0123456789');
            foreach ($params as $key => $param) {
                $key = str_replace($numbers, '', $key);
                $url .= '&' . $key . '=' . $param;
            }
        }

        $username = $this->_config['username'];
        $password = $this->_config['password'];
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        curl_setopt($ch, CURLOPT_USERPWD, "$username:$password");
        $result = $this->executeRequest($ch);
        if ($result === false) {
            throw new Server_Exception('Virtualmin request failed (cURL ' . curl_errno($ch) . ').');
        }

        $json = json_decode($result, true);

        if (isset($json['full_error'])) {
            throw new Server_Exception($json['full_error']);
        }

        return $json;
    }

    /**
     * Forms server url.
     */
    private function _getUrl(): string
    {
        $url = (isset($this->_config['secure']) && $this->_config['secure']) ? 'https://' : 'http://';
        $url .= $this->_config['host'] . ':' . $this->_config['port'] . '/virtual-server/remote.cgi';

        return $url;
    }

    /**
     * Creates reseller.
     *
     * @throws Server_Exception
     */
    private function _createReseller(Server_Account $a): bool
    {
        if (!$this->_checkCommand('create-reseller')) {
            throw new Server_Exception('Create reseller command is only available in Virtualmin PRO version');
        }

        $p = $a->getPackage();
        $client = $a->getClient();
        $params = [
            'name' => $a->getUsername(),
            'pass' => $a->getPassword(),
            'email' => $client->getEmail(),
            'max-doms' => ($p->getMaxDomains() == 'unlimited') ? 'UNLIMITED' : (int) $p->getMaxDomains(),
            'max-aliasdoms' => ($p->getMaxDomains() == 'unlimited') ? 'UNLIMITED' : (int) $p->getMaxDomains(),
            'max-realdoms' => ($p->getMaxDomains() == 'unlimited') ? 'UNLIMITED' : (int) $p->getMaxDomains(),
            'max-quota' => ($p->getQuota() == 'unlimited') ? 'UNLIMITED' : (int) $p->getQuota() * 1024,
            'max-mailboxes' => (int) $p->getMaxPop(),
            'max-aliases' => (int) $p->getMaxDomains() ? $p->getMaxDomains() : 1,
            'max-dbs' => ($p->getMaxSql() == 'unlimited') ? 'UNLIMITED' : (int) $p->getMaxSql(),
            'max-bw' => ($p->getBandwidth() == 'unlimited') ? 'UNLIMITED' : (int) $p->getBandwidth() * 1024 * 1024,
            'allow1' => 'dns',		// BIND DNS domain
            'allow2' => 'web',		// Apache website
            'allow3' => 'webmin',	// Webmin login
            'allow4' => 'dir',		// Home directory
            'allow5' => 'virt',		// Virtual IP address
            'nameserver1' => $a->getNs1(),
            'nameserver2' => $a->getNs2(),
            'nameserver3' => $a->getNs3(),
            'nameserver4' => $a->getNs4(),
        ];
        if ($p->getMaxPop()) {
            $params['allow6'] = 'mail';
        }
        if ($p->getMaxFtp() > 0) {
            $params['allow7'] = 'ftp';
        }
        if ($p->getMaxSql() > 0) {
            $params['allow8'] = 'mysql';
        }

        $response = $this->_makeRequest('create-reseller', $params);

        if (isset($response['status']) && $response['status'] == 'success') {
            return true;
        }
        $placeholders = ['action' => __trans('create reseller account'), 'type' => 'Virtualmin'];

        throw new Server_Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
    }

    /**
     * Get available commands list.
     */
    private function _getCommands()
    {
        $response = $this->_makeRequest('list-commands');

        return $response['output'];
    }

    /**
     * Checks if command is available.
     *
     * @param string $command
     */
    private function _checkCommand($command): bool
    {
        $commands = $this->_getCommands();

        if (!str_contains($commands, $command)) {
            return false;
        }

        return true;
    }

    private function _createUser(Server_Account $a): bool
    {
        $params = [
            'domain' => $a->getDomain(),
            'pass' => $a->getPassword(),
            'email' => $a->getClient()?->getEmail(),
            'user' => $a->getUsername(),
            'plan' => $this->planName($a->getPackage()),
            'features-from-plan' => '',
            'limits-from-plan' => '',
        ];
        if (!$a->getIp()) {
            $params['allocate-ip'] = '';
        } else {
            $params['shared-ip'] = $a->getIp();
            $params['ip-already'] = '';
        }

        $response = $this->_makeRequest('create-domain', $params);

        if (isset($response['status']) && $response['status'] == 'success') {
            return true;
        }
        $placeholders = ['action' => __trans('create account'), 'type' => 'Virtualmin'];

        throw new Server_Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
    }

    /**
     * Suspends user's account.
     *
     * @throws Server_Exception
     */
    private function _suspendUser(Server_Account $a): bool
    {
        $params = [
            'domain' => $a->getDomain(),
        ];

        $response = $this->_makeRequest('disable-domain', $params);

        if (isset($response['status']) && $response['status'] == 'success') {
            return true;
        }
        $placeholders = ['action' => __trans('suspend account'), 'type' => 'Virtualmin'];

        throw new Server_Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
    }

    /**
     * Unsuspends user's account.
     *
     * @throws Server_Exception
     */
    private function _unsuspendUser(Server_Account $a): bool
    {
        $params = [
            'domain' => $a->getDomain(),
        ];

        $response = $this->_makeRequest('enable-domain', $params);

        if (isset($response['status']) && $response['status'] == 'success') {
            return true;
        }
        $placeholders = ['action' => __trans('unsuspend account'), 'type' => 'Virtualmin'];

        throw new Server_Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
    }

    /**
     * Changes user's password.
     *
     * @throws Server_Exception
     */
    private function _changeUserPassword(Server_Account $a, $newPassword): bool
    {
        $params = [
            'domain' => $a->getDomain(),
            'pass' => $newPassword,
        ];

        $response = $this->_makeRequest('modify-domain', $params);

        if (isset($response['status']) && $response['status'] == 'success') {
            return true;
        }
        $placeholders = ['action' => __trans('change account password'), 'type' => 'Virtualmin'];

        throw new Server_Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
    }

    /**
     * Cancels user's account.
     *
     * @throws Server_Exception
     */
    private function _cancelUser(Server_Account $a): bool
    {
        $params = [
            'domain' => $a->getDomain(),
        ];

        $response = $this->_makeRequest('delete-domain', $params);

        if (isset($response['status']) && $response['status'] == 'success') {
            return true;
        }
        $placeholders = ['action' => __trans('cancel account'), 'type' => 'Virtualmin'];

        throw new Server_Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
    }

    private function _cancelReseller(Server_Account $a): bool
    {
        if (!$this->_checkCommand('create-reseller')) {
            throw new Server_Exception('Cancel reseller command only available in Virtualmin PRO version');
        }
        $params = [
            'name' => $a->getUsername(),
        ];

        $response = $this->_makeRequest('delete-reseller', $params);

        if (isset($response['status']) && $response['status'] == 'success') {
            return true;
        }

        throw new Server_Exception('Failed to delete reseller');
    }

    private function _changeResellerPassword(Server_Account $a, $newPassword): bool
    {
        if (!$this->_checkCommand('modify-reseller')) {
            throw new Server_Exception('Modify reseller command is only available in Virtualmin PRO version');
        }
        $params = [
            'name' => $a->getUsername(),
            'pass' => $this->_encodePassword($newPassword),
        ];

        $response = $this->_makeRequest('modify-reseller', $params);

        if (isset($response['status']) && $response['status'] == 'success') {
            return true;
        }

        throw new Server_Exception('Failed to change reseller\'s password');
    }

    private function _modifyReseller(Server_Account $a): bool
    {
        if (!$this->_checkCommand('modify-reseller')) {
            throw new Server_Exception('Modify reseller command is only available in Virtualmin PRO version');
        }

        $p = $a->getPackage();
        $client = $a->getClient();
        $params = [
            'name' => $a->getUsername(),
            'pass' => $this->_encodePassword($a->getPassword()),
            'email' => $client->getEmail(),
            'max-doms' => ($p->getMaxDomains() == 'unlimited') ? 'UNLIMITED' : $p->getMaxDomains(),
            'max-aliasdoms' => ($p->getMaxDomains() == 'unlimited') ? 'UNLIMITED' : $p->getMaxDomains(),
            'max-realdoms' => ($p->getMaxDomains() == 'unlimited') ? 'UNLIMITED' : $p->getMaxDomains(),
            'max-quota' => ($p->getQuota() == 'unlimited') ? 'UNLIMITED' : (int) $p->getQuota() * 1024,
            'max-mailboxes' => (int) $p->getMaxPop(),
            'max-aliases' => (int) $p->getMaxDomains() ? $p->getMaxDomains() : 1,
            'max-dbs' => ($p->getMaxSql() == 'unlimited') ? 'UNLIMITED' : (int) $p->getMaxSql(),
            'max-bw' => ($p->getBandwidth() == 'unlimited') ? 'UNLIMITED' : (int) $p->getBandwidth() * 1024 * 1024,
            'allow1' => 'dns',		// BIND DNS domain
            'allow2' => 'web',		// Apache website
            'allow3' => 'webmin',	// Webmin login
            'allow4' => 'dir',		// Home directory
            'allow5' => 'virt',		// Virtual IP address
            'nameserver1' => $a->getNs1(),
            'nameserver2' => $a->getNs2(),
            'nameserver3' => $a->getNs3(),
            'nameserver4' => $a->getNs4(),
        ];
        if ($p->getMaxPop()) {
            $params['allow6'] = 'mail';
        }
        if ($p->getMaxFtp() > 0) {
            $params['allow7'] = 'ftp';
        }
        if ($p->getMaxSql() > 0) {
            $params['allow8'] = 'mysql';
        }

        $response = $this->_makeRequest('modify-reseller', $params);

        if (isset($response['status']) && $response['status'] == 'success') {
            return true;
        }
        $placeholders = ['action' => __trans('create reseller account'), 'type' => 'Virtualmin'];

        throw new Server_Exception('Failed to :action: on the :type: server, check the error logs for further details', $placeholders);
    }

    /**
     * Remove all special chars, this will need to be revisited.
     */
    private function _encodePassword($password): string
    {
        return urlencode($password);
    }
}
