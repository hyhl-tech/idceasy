<?php
/**
 * WHMCS 上游货源驱动
 *
 * 拉取产品：GetProducts
 * 开通服务：AddOrder -> AcceptOrder -> GetClientsProducts / ModuleCreate
 * 生命周期：ModuleSuspend / ModuleUnsuspend / ModuleTerminate / ModuleChangePassword / ModuleChangePackage
 * 续费：UpdateClientProduct（或按配置重新下单）
 */
namespace app\service\supplier;

use app\service\WhmcsSync;

class WhmcsDriver extends Driver
{
    protected function call(string $action, array $params = []): array
    {
        $res = WhmcsSync::call([
            'api_url' => (string)($this->supplier['api_url'] ?? ''),
            'identifier' => (string)($this->supplier['identifier'] ?? ''),
            'secret' => (string)($this->supplier['secret'] ?? ''),
            'timeout' => (int)$this->configValue('timeout', 30),
            'verify' => (string)$this->configValue('verify_ssl', '1') !== '0',
        ], $action, $params);
        if (($res['result'] ?? '') !== 'success') {
            throw new \RuntimeException((string)($res['message'] ?? ('WHMCS ' . $action . ' 调用失败')));
        }
        return $res;
    }

    public function test(): array
    {
        try {
            $res = $this->call('Ping');
            return $this->ok(['msg' => 'WHMCS 连接成功' . (!empty($res['version']) ? '，版本 ' . $res['version'] : '')]);
        } catch (\Throwable $e) {
            return $this->fail('WHMCS: ' . $e->getMessage());
        }
    }

    protected function rows(array $res, string $container, string $item): array
    {
        $data = $res[$container] ?? [];
        if (isset($data[$item]) && is_array($data[$item])) return $data[$item];
        if (isset($data[0]) || $data === []) return $data;
        // 单条记录
        return isset($data['id']) || isset($data['pid']) ? [$data] : $data;
    }

    public function fetchProducts(): array
    {
        $res = $this->call('GetProducts');
        $rows = $this->rows($res, 'products', 'product');
        $products = [];
        foreach ($rows as $p) {
            if (!is_array($p)) continue;
            $remoteId = (string)($p['pid'] ?? $p['id'] ?? '');
            if ($remoteId === '') continue;
            $pricingRaw = $p['pricing'] ?? [];
            $currency = strtoupper((string)($this->supplier['currency'] ?? 'USD')) ?: 'USD';
            // 可能是 {USD:{monthly:...}} 也可能是 {monthly:...}
            $sets = $pricingRaw;
            $cycleKeys = ['monthly', 'quarterly', 'semiannually', 'annually', 'biennially', 'triennially', 'onetime'];
            $isFlat = false;
            foreach ($cycleKeys as $ck) if (isset($pricingRaw[$ck])) { $isFlat = true; break; }
            if ($isFlat) $sets = [$currency => $pricingRaw];
            $chosen = null;
            if (isset($sets[$currency])) $chosen = $sets[$currency];
            else {
                foreach ($sets as $key => $set) {
                    if (is_array($set) && (isset($key) || $set)) { $chosen = $set; if (preg_match('/^[A-Z]{3}$/', (string)$key)) $currency = (string)$key; break; }
                }
            }
            if (!is_array($chosen)) $chosen = [];
            $setupKeys = [
                'monthly' => 'msetupfee', 'quarterly' => 'qsetupfee', 'semiannually' => 'ssetupfee',
                'annually' => 'asetupfee', 'biennially' => 'bsetupfee', 'triennially' => 'tsetupfee',
                'onetime' => 'setupfee',
            ];
            $pricing = [];
            foreach ($this->cycleMap() as $local => $remoteCycle) {
                if (!isset($chosen[$remoteCycle])) continue;
                $price = (float)$chosen[$remoteCycle];
                if ($price < 0) continue;
                $setup = (float)($chosen[$setupKeys[$remoteCycle] ?? ''] ?? 0);
                $pricing[$local] = ['price' => $price, 'setup_fee' => max(0, $setup), 'currency' => $currency];
            }
            if (!$pricing) continue;
            $type = 'host';
            $serverType = strtolower((string)($p['servertype'] ?? $p['type'] ?? ''));
            if (str_contains($serverType, 'ssl')) $type = 'ssl';
            elseif (str_contains($serverType, 'domain')) $type = 'domain';
            elseif (str_contains($serverType, 'server') || str_contains($serverType, 'vps')) $type = 'vps';
            $stock = 0;
            if (strtolower((string)($p['stockcontrol'] ?? '')) === 'on') $stock = max(0, (int)($p['qty'] ?? 0));
            $products[] = [
                'remote_id' => $remoteId,
                'name' => (string)($p['name'] ?? ('产品 #' . $remoteId)),
                'group' => (string)($p['groupname'] ?? $p['productgroup'] ?? $p['gid'] ?? '默认'),
                'type' => $type,
                'description' => strip_tags((string)($p['description'] ?? '')),
                'module' => (string)($p['module'] ?? ''),
                'pricing' => $pricing,
                'stock' => $stock,
                'raw' => $p,
            ];
        }
        return $this->ok(['products' => $products, 'msg' => '已拉取 ' . count($products) . ' 个产品']);
    }

    protected function ensureClient(array $user): int
    {
        $email = strtolower(trim((string)($user['email'] ?? '')));
        if ($email === '') throw new \RuntimeException('客户邮箱为空，无法在 WHMCS 建立账户');
        try {
            $res = $this->call('GetClientsDetails', ['email' => $email]);
            $client = $res['client'] ?? $res;
            if (!empty($client['id'])) return (int)$client['id'];
        } catch (\Throwable $e) {
            // 未找到时继续创建
        }
        $name = trim((string)($user['name'] ?? ''));
        $first = $name !== '' ? mb_substr($name, 0, 1) : 'Client';
        $last = $name !== '' ? (mb_substr($name, 1) ?: 'User') : 'User';
        $res = $this->call('AddClient', [
            'firstname' => $first, 'lastname' => $last, 'email' => $email,
            'companyname' => (string)($user['company'] ?? ''),
            'phonenumber' => (string)($user['phone'] ?? ''),
            'address1' => (string)($user['address'] ?? ''),
            'city' => (string)($user['city'] ?? ''),
            'state' => (string)($user['province'] ?? ''),
            'postcode' => (string)($user['postcode'] ?? ''),
            'country' => strtoupper((string)($user['country'] ?? 'CN')) ?: 'CN',
            'password2' => generate_password(16), 'noemail' => 1,
        ]);
        if (empty($res['clientid'])) throw new \RuntimeException('WHMCS 创建客户失败');
        return (int)$res['clientid'];
    }

    public function createService(array $mapping, array $params): array
    {
        $host = $params['host'] ?? [];
        $user = $params['user'] ?? [];
        $product = $params['product'] ?? [];
        $cycle = (string)($params['cycle'] ?? $host['cycle'] ?? 'monthly');
        $billing = $this->cycleMap()[$cycle] ?? 'monthly';
        $clientId = $this->ensureClient($user);
        $domain = (string)($host['domain'] ?? '');
        $order = $this->call('AddOrder', [
            'clientid' => $clientId,
            'pid' => (int)($mapping['remote_id'] ?? 0),
            'domain' => $domain,
            'billingcycle' => $billing,
            'paymentmethod' => (string)$this->configValue('paymentmethod', 'mailin'),
            'noinvoice' => (int)$this->configValue('noinvoice', 0),
            'noemail' => (int)$this->configValue('noemail', 1),
            'notes' => 'idceasy 货源订单 #' . (int)($host['id'] ?? 0),
        ]);
        $orderId = (int)($order['orderid'] ?? 0);
        if ($orderId <= 0) throw new \RuntimeException('WHMCS 下单失败：未返回订单号');
        $accepted = false;
        if ((string)$this->configValue('auto_accept', '1') === '1') {
            try {
                $this->call('AcceptOrder', ['orderid' => $orderId]);
                $accepted = true;
            } catch (\Throwable $e) {
                // 下单成功但接受失败，保留 pending 状态由人工/同步处理
            }
        }
        $service = $this->findServiceByDomain($clientId, $domain, (string)($mapping['remote_id'] ?? ''));
        if ($service) {
            $serviceId = (string)($service['id'] ?? '');
            if ($serviceId !== '' && (string)$this->configValue('module_create', '0') === '1') {
                try { $this->call('ModuleCreate', ['serviceid' => (int)$serviceId]); } catch (\Throwable $e) {}
            }
            return $this->ok([
                'remote_id' => $serviceId,
                'remote_type' => 'service',
                'remote_data' => ['service' => $service, 'order_id' => $orderId, 'client_id' => $clientId],
                'username' => (string)($service['username'] ?? ''),
                'msg' => '已在上游开通',
            ]);
        }
        return $this->ok([
            'remote_id' => 'order:' . $orderId,
            'remote_type' => 'order',
            'remote_data' => ['order_id' => $orderId, 'client_id' => $clientId, 'domain' => $domain, 'accepted' => $accepted],
            'msg' => '上游订单已创建，服务开通结果稍后同步',
        ]);
    }

    protected function findServiceByDomain(int $clientId, string $domain, string $productId = ''): ?array
    {
        try {
            $res = $this->call('GetClientsProducts', ['clientid' => $clientId, 'limitnum' => 200]);
            $rows = $this->rows($res, 'products', 'product');
            $byDomain = null;
            foreach ($rows as $row) {
                if (!is_array($row)) continue;
                if (strcasecmp((string)($row['domain'] ?? ''), $domain) === 0) {
                    if ($productId === '' || (string)($row['pid'] ?? $row['productid'] ?? '') === $productId) return $row;
                    $byDomain = $byDomain ?: $row;
                }
            }
            return $byDomain;
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function resolveServiceId(array $service): int
    {
        $remoteId = (string)($service['remote_id'] ?? '');
        if (ctype_digit($remoteId) && (int)$remoteId > 0) return (int)$remoteId;
        $data = json_decode((string)($service['remote_data'] ?? ''), true) ?: [];
        $clientId = (int)($data['client_id'] ?? $data['service']['clientid'] ?? 0);
        $domain = (string)($data['domain'] ?? $data['service']['domain'] ?? '');
        if ($clientId && $domain !== '') {
            $found = $this->findServiceByDomain($clientId, $domain);
            if ($found && !empty($found['id'])) return (int)$found['id'];
        }
        return 0;
    }

    public function serviceAction(array $service, string $action, array $extra = []): array
    {
        if ($action === 'renew') return $this->renewService($service, max(1, (int)($extra['months'] ?? 1)));
        $serviceId = $this->resolveServiceId($service);
        if ($serviceId <= 0) return $this->fail('未找到上游服务 ID，请先同步服务状态');
        try {
            switch ($action) {
                case 'create':
                    $res = $this->call('ModuleCreate', ['serviceid' => $serviceId]);
                    return $this->ok(['msg' => '上游已执行开通', 'data' => $res]);
                case 'suspend':
                    $res = $this->call('ModuleSuspend', ['serviceid' => $serviceId, 'suspendreason' => (string)($extra['reason'] ?? '欠费暂停')]);
                    return $this->ok(['msg' => '上游已暂停', 'data' => $res]);
                case 'unsuspend':
                    $res = $this->call('ModuleUnsuspend', ['serviceid' => $serviceId]);
                    return $this->ok(['msg' => '上游已解除暂停', 'data' => $res]);
                case 'terminate':
                    $res = $this->call('ModuleTerminate', ['serviceid' => $serviceId]);
                    return $this->ok(['msg' => '上游已删除', 'data' => $res]);
                case 'password':
                    $password = (string)($extra['password'] ?? '');
                    if (strlen($password) < 8) return $this->fail('密码至少 8 位');
                    $res = $this->call('ModuleChangePassword', ['serviceid' => $serviceId, 'password' => $password]);
                    return $this->ok(['msg' => '上游密码已修改', 'data' => $res]);
                case 'upgrade':
                    $res = $this->call('ModuleChangePackage', ['serviceid' => $serviceId]);
                    return $this->ok(['msg' => '上游已执行升降配', 'data' => $res]);
                case 'usage':
                    return $this->fail('WHMCS 不提供统一的用量查询接口');
                case 'login':
                    try {
                        $res = $this->call('CreateSsoToken', ['client_id' => (int)($extra['client_id'] ?? 0), 'destination' => 'sso:custom_redirect']);
                        return $this->ok(['url' => (string)($res['redirect_url'] ?? ''), 'data' => $res]);
                    } catch (\Throwable $e) {
                        return $this->fail('WHMCS 单点登录不可用：' . $e->getMessage());
                    }
                default:
                    return $this->fail('不支持的操作：' . $action);
            }
        } catch (\Throwable $e) {
            return $this->fail('WHMCS: ' . $e->getMessage());
        }
    }

    public function fetchServices(array $services): array
    {
        $out = [];
        foreach ($services as $service) {
            $serviceId = $this->resolveServiceId($service);
            if ($serviceId <= 0) continue;
            try {
                $res = $this->call('GetClientsProducts', ['serviceid' => $serviceId, 'limitnum' => 10]);
                $rows = $this->rows($res, 'products', 'product');
                $row = $rows[0] ?? null;
                if (!$row && !empty($service['remote_data'])) {
                    $data = json_decode((string)$service['remote_data'], true) ?: [];
                    $domain = (string)($data['domain'] ?? '');
                    $clientId = (int)($data['client_id'] ?? 0);
                    if ($domain !== '' && $clientId) $row = $this->findServiceByDomain($clientId, $domain);
                }
                if ($row) $out[(string)$service['remote_id']] = $row;
            } catch (\Throwable $e) {
                continue;
            }
        }
        return $out;
    }

    public function renewService(array $service, int $months): array
    {
        $serviceId = $this->resolveServiceId($service);
        if ($serviceId <= 0) return $this->fail('未找到上游服务 ID');
        $data = json_decode((string)($service['remote_data'] ?? ''), true) ?: [];
        $current = (string)($data['service']['nextduedate'] ?? $data['nextduedate'] ?? '');
        $base = $current !== '' ? $current : date('Y-m-d');
        $next = add_months(max(1, $months), $base);
        $mode = (string)$this->configValue('renew_mode', 'update');
        try {
            if ($mode === 'order') {
                $clientId = (int)($data['client_id'] ?? ($data['service']['clientid'] ?? 0));
                $pid = (int)($data['service']['pid'] ?? $data['service']['productid'] ?? 0);
                $domain = (string)($data['service']['domain'] ?? '');
                if (!$clientId || !$pid) throw new \RuntimeException('缺少客户或产品信息，无法重新下单');
                $order = $this->call('AddOrder', [
                    'clientid' => $clientId, 'pid' => $pid, 'domain' => $domain,
                    'billingcycle' => 'monthly', 'paymentmethod' => (string)$this->configValue('paymentmethod', 'mailin'),
                    'noemail' => 1,
                ]);
                if (!empty($order['orderid']) && (string)$this->configValue('auto_accept', '1') === '1') {
                    $this->call('AcceptOrder', ['orderid' => (int)$order['orderid']]);
                }
            }
            $res = $this->call('UpdateClientProduct', [
                'serviceid' => $serviceId, 'nextduedate' => $next, 'status' => 'Active',
            ]);
            return $this->ok(['expire_date' => $next, 'data' => $res]);
        } catch (\Throwable $e) {
            return $this->fail('WHMCS 续费失败：' . $e->getMessage());
        }
    }

    public function changePackage(array $service, array $mapping): array
    {
        return $this->serviceAction($service, 'upgrade');
    }

    public function pushOrder(array $order): array
    {
        try {
            $clientId = $this->ensureClient((array)($order['user'] ?? []));
            $items = (array)($order['items'] ?? []);
            $results = [];
            foreach ($items as $item) {
                $pid = (int)($item['remote_id'] ?? 0);
                if ($pid <= 0) continue;
                $res = $this->call('AddOrder', [
                    'clientid' => $clientId, 'pid' => $pid,
                    'domain' => (string)($item['domain'] ?? ''),
                    'billingcycle' => $this->cycleMap()[(string)($item['cycle'] ?? 'monthly')] ?? 'monthly',
                    'paymentmethod' => (string)$this->configValue('paymentmethod', 'mailin'),
                    'noemail' => 1,
                ]);
                $results[] = $res;
            }
            return $this->ok(['orders' => $results, 'msg' => '已推送 ' . count($results) . ' 项到 WHMCS']);
        } catch (\Throwable $e) {
            return $this->fail('WHMCS: ' . $e->getMessage());
        }
    }
}
