<?php
/**
 * 通用 Webhook 通知渠道（可接企业微信、自建消息中心、短信网关的 Webhook 入口）
 */
return new class extends \plugins\Notification {
    public function info(): array
    {
        return [
            'id' => 'webhook', 'title' => '通用 Webhook', 'version' => '1.0', 'author' => 'idceasy',
            'description' => '把事件以 JSON POST 到任意 HTTP 接口，可配合自建通知中心或短信网关。',
            'fields' => [
                ['name' => 'url', 'label' => 'Webhook 地址', 'type' => 'text', 'required' => true],
                ['name' => 'secret', 'label' => '签名密钥', 'type' => 'password', 'help' => '使用 HMAC-SHA256 签名，放在 X-ICE-SIGN 请求头'],
                ['name' => 'events', 'label' => '订阅事件', 'type' => 'text', 'help' => '留空表示全部'],
                ['name' => 'headers', 'label' => '附加请求头', 'type' => 'textarea', 'help' => '每行 Key: Value'],
            ],
        ];
    }

    public function channel(): string
    {
        return 'webhook';
    }

    public function send(string $event, array $data, array $message): array
    {
        $url = (string)$this->config('url', '');
        if ($url === '') return $this->fail('请配置 Webhook 地址');
        $payload = json_encode([
            'event' => $event, 'message' => $message, 'data' => $data,
            'site' => cfg('site_name', 'idceasy'), 'time' => now(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers = ['Content-Type: application/json', 'X-ICE-EVENT: ' . $event];
        $secret = (string)$this->config('secret', '');
        if ($secret !== '') $headers[] = 'X-ICE-SIGN: ' . hash_hmac('sha256', $payload, $secret);
        foreach (preg_split('/\r?\n/', (string)$this->config('headers', '')) as $line) {
            $line = trim($line);
            if ($line !== '' && str_contains($line, ':')) $headers[] = $line;
        }
        $res = $this->http('POST', $url, [], $headers, ['raw' => $payload, 'timeout' => 15]);
        if ($res['error'] !== '') return $this->fail('网络错误：' . $res['error']);
        if ($res['code'] >= 400) return $this->fail('接口返回 HTTP ' . $res['code']);
        return $this->ok(['msg' => 'Webhook 已送达']);
    }
};
