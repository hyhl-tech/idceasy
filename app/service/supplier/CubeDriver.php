<?php
/**
 * 魔方财务 / Bridge v1 上游货源驱动
 *
 * 协议：POST {api_url}/api/cube  {"action":"...","data":{...}}
 * 认证：X-ICE-KEY，可选 HMAC 签名。
 */
namespace app\service\supplier;

class CubeDriver extends Driver
{
    protected function api(string $action, array $data = []): array
    {
        $url = rtrim((string)($this->supplier['api_url'] ?? ''), '/') . '/api/cube';
        $payload = json_encode(['action' => $action, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers = ['Content-Type: application/json', 'X-ICE-KEY: ' . (string)($this->supplier['api_key'] ?? '')];
        if ((string)$this->configValue('sign', '0') === '1') {
            $ts = (string)time();
            $headers[] = 'X-ICE-TIMESTAMP: ' . $ts;
            $headers[] = 'X-ICE-SIGN: ' . hash_hmac('sha256', $ts . $payload, (string)($this->supplier['api_key'] ?? ''));
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => (int)$this->configValue('timeout', 30),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => (string)$this->configValue('verify_ssl', '1') !== '0',
            CURLOPT_SSL_VERIFYHOST => (string)$this->configValue('verify_ssl', '1') !== '0' ? 2 : 0,
            CURLOPT_USERAGENT => 'idceasy/' . \think\App::version(),
        ]);
        $body = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);
        if ($body === false) throw new \RuntimeException('网络错误：' . $error);
        $json = json_decode((string)$body, true);
        if (!is_array($json)) throw new \RuntimeException('上游返回格式异常：' . mb_substr((string)$body, 0, 200));
        if ((int)($json['code'] ?? -1) !== 0) throw new \RuntimeException((string)($json['msg'] ?? 'Bridge 调用失败'));
        return is_array($json['data'] ?? null) ? $json['data'] : ['data' => ($json['data'] ?? null)];
    }

    public function test(): array
    {
        try {
            $data = $this->api('ping');
            return $this->ok(['msg' => '魔方 Bridge 连接成功' . (!empty($data['version']) ? '，对方版本 ' . $data['version'] : '')]);
        } catch (\Throwable $e) {
            return $this->fail('魔方 Bridge: ' . $e->getMessage());
        }
    }

    public function fetchProducts(): array
    {
        $data = $this->api('product.list', ['limit' => 500]);
        $rows = $data['items'] ?? $data;
        if (!is_array($rows)) $rows = [];
        $products = [];
        foreach ($rows as $p) {
            if (!is_array($p)) continue;
            $remoteId = (string)($p['id'] ?? '');
            if ($remoteId === '') continue;
            $currency = strtoupper((string)($p['currency'] ?? $this->supplier['currency'] ?? 'CNY')) ?: 'CNY';
            $pricing = [];
            foreach ((array)($p['pricing'] ?? []) as $cycle => $row) {
                if (!in_array($cycle, array_keys($this->cycleMap()), true)) continue;
                $price = is_array($row) ? (float)($row['price'] ?? 0) : (float)$row;
                $setup = is_array($row) ? (float)($row['setup_fee'] ?? 0) : 0.0;
                if ($price < 0) continue;
                $pricing[$cycle] = ['price' => $price, 'setup_fee' => max(0, $setup), 'currency' => $currency];
            }
            if (!$pricing) continue;
            $products[] = [
                'remote_id' => $remoteId,
                'name' => (string)($p['name'] ?? ('产品 #' . $remoteId)),
                'group' => (string)($p['group'] ?? $p['group_name'] ?? '默认'),
                'type' => (string)($p['type'] ?? 'host'),
                'description' => strip_tags((string)($p['description'] ?? '')),
                'module' => (string)($p['module'] ?? 'supplier'),
                'pricing' => $pricing,
                'stock' => max(0, (int)($p['stock'] ?? 0)),
                'raw' => $p,
            ];
        }
        return $this->ok(['products' => $products, 'msg' => '已拉取 ' . count($products) . ' 个产品']);
    }

    protected function ensureClient(array $user): int
    {
        $email = strtolower(trim((string)($user['email'] ?? '')));
        if ($email === '') throw new \RuntimeException('客户邮箱为空');
        try {
            $data = $this->api('client.get', ['email' => $email]);
            if (!empty($data['id'])) return (int)$data['id'];
        } catch (\Throwable $e) {
            // 继续创建
        }
        $name = (string)($user['name'] ?? $email);
        $data = $this->api('client.create', [
            'email' => $email, 'name' => $name, 'company' => (string)($user['company'] ?? ''),
            'phone' => (string)($user['phone'] ?? ''), 'country' => (string)($user['country'] ?? 'CN'),
            'currency' => (string)($user['currency'] ?? base_currency()),
        ]);
        if (empty($data['id'])) throw new \RuntimeException('魔方创建客户失败');
        return (int)$data['id'];
    }

    public function createService(array $mapping, array $params): array
    {
        $host = $params['host'] ?? [];
        $user = $params['user'] ?? [];
        $clientId = $this->ensureClient($user);
        $item = [
            'product_id' => (int)($mapping['remote_id'] ?? 0),
            'cycle' => (string)($host['cycle'] ?? 'monthly'),
            'qty' => 1,
            'domain' => (string)($host['domain'] ?? ''),
        ];
        $order = $this->api('order.create', [
            'user_id' => $clientId, 'items' => [$item],
            'note' => 'idceasy 货源订单 #' . (int)($host['id'] ?? 0),
        ]);
        if (empty($order['invoice_id'])) throw new \RuntimeException('魔方下单失败：未返回账单');
        $paid = false;
        if ((string)$this->configValue('auto_pay', '1') === '1') {
            try {
                $this->api('invoice.pay', [
                    'invoice_id' => (int)$order['invoice_id'],
                    'amount' => (float)($order['total'] ?? 0),
                    'trade_no' => 'SUP' . (int)($order['order_id'] ?? 0),
                    'gateway' => 'supplier',
                ]);
                $paid = true;
            } catch (\Throwable $e) {
                // 支付失败则等待人工到上游付款
            }
        }
        $remoteHost = $this->findHost((string)($host['domain'] ?? ''));
        $remoteId = (string)($remoteHost['id'] ?? '');
        return $this->ok([
            'remote_id' => $remoteId !== '' ? $remoteId : 'order:' . (string)($order['order_id'] ?? ''),
            'remote_type' => $remoteId !== '' ? 'host' : 'order',
            'remote_data' => [
                'host' => $remoteHost, 'order_id' => (int)($order['order_id'] ?? 0),
                'invoice_id' => (int)$order['invoice_id'], 'client_id' => $clientId, 'paid' => $paid,
            ],
            'username' => (string)($remoteHost['username'] ?? ''),
            'msg' => $paid ? '已在上游开通并支付' : '上游订单已创建，等待支付',
        ]);
    }

    protected function findHost(string $domain): ?array
    {
        try {
            $data = $this->api('host.list', ['limit' => 500]);
            $rows = $data['items'] ?? $data;
            foreach ((array)$rows as $row) {
                if (is_array($row) && strcasecmp((string)($row['domain'] ?? ''), $domain) === 0) return $row;
            }
        } catch (\Throwable $e) {}
        return null;
    }

    public function serviceAction(array $service, string $action, array $extra = []): array
    {
        if ($action === 'renew') return $this->renewService($service, max(1, (int)($extra['months'] ?? 1)));
        $remoteId = (string)($service['remote_id'] ?? '');
        if (!ctype_digit($remoteId) || (int)$remoteId <= 0) return $this->fail('未找到上游服务 ID，请先同步服务状态');
        $payload = ['id' => (int)$remoteId, 'action' => $action];
        if ($action === 'password') $payload['password'] = (string)($extra['password'] ?? '');
        if ($action === 'upgrade') {
            $payload['product_id'] = (int)($extra['remote_product_id'] ?? 0);
            $payload['cycle'] = (string)($extra['cycle'] ?? 'monthly');
        }
        try {
            $data = $this->api('host.action', $payload);
            return $this->ok(['msg' => '上游操作完成', 'data' => $data]);
        } catch (\Throwable $e) {
            return $this->fail('魔方: ' . $e->getMessage());
        }
    }

    public function fetchServices(array $services): array
    {
        $out = [];
        try {
            $data = $this->api('host.list', ['limit' => 500]);
            $rows = $data['items'] ?? $data;
            $map = [];
            foreach ((array)$rows as $row) if (is_array($row) && isset($row['id'])) $map[(string)$row['id']] = $row;
            foreach ($services as $service) {
                $id = (string)($service['remote_id'] ?? '');
                if (isset($map[$id])) $out[$id] = $map[$id];
            }
        } catch (\Throwable $e) {}
        return $out;
    }

    public function renewService(array $service, int $months): array
    {
        $remoteId = (string)($service['remote_id'] ?? '');
        if (!ctype_digit($remoteId) || (int)$remoteId <= 0) return $this->fail('未找到上游服务 ID');
        try {
            $data = $this->api('host.action', ['id' => (int)$remoteId, 'action' => 'renew', 'months' => max(1, $months)]);
            $expire = (string)($data['expire_date'] ?? $data['next_due'] ?? '');
            return $this->ok(['expire_date' => $expire, 'data' => $data]);
        } catch (\Throwable $e) {
            return $this->fail('魔方续费失败：' . $e->getMessage());
        }
    }

    public function changePackage(array $service, array $mapping): array
    {
        return $this->serviceAction($service, 'upgrade', ['remote_product_id' => (int)($mapping['remote_id'] ?? 0)]);
    }

    public function usage(array $service): array
    {
        $data = $this->serviceAction($service, 'usage');
        if (empty($data['ok'])) return $data;
        return $this->ok(['raw' => $data['data'] ?? []]);
    }

    public function loginUrl(array $service): array
    {
        $data = $this->serviceAction($service, 'login');
        if (empty($data['ok'])) return $data;
        $url = (string)($data['data']['url'] ?? '');
        return $url !== '' ? $this->ok(['url' => $url]) : $this->fail('上游未返回登录地址');
    }

    public function pushOrder(array $order): array
    {
        try {
            $clientId = $this->ensureClient((array)($order['user'] ?? []));
            $items = [];
            foreach ((array)($order['items'] ?? []) as $item) {
                $items[] = [
                    'product_id' => (int)($item['remote_id'] ?? 0),
                    'cycle' => (string)($item['cycle'] ?? 'monthly'),
                    'qty' => (int)($item['qty'] ?? 1),
                    'domain' => (string)($item['domain'] ?? ''),
                ];
            }
            $res = $this->api('order.create', ['user_id' => $clientId, 'items' => $items]);
            return $this->ok(['data' => $res, 'msg' => '已推送到魔方']);
        } catch (\Throwable $e) {
            return $this->fail('魔方: ' . $e->getMessage());
        }
    }
}
