<?php
/**
 * 飞书 / Lark 群机器人通知渠道
 */
return new class extends \plugins\Notification {
    public function info(): array
    {
        return [
            'id' => 'feishu', 'title' => '飞书群机器人', 'version' => '1.0', 'author' => 'idceasy',
            'description' => '通过飞书自定义机器人 Webhook 推送系统事件。',
            'fields' => [
                ['name' => 'webhook', 'label' => 'Webhook 地址', 'type' => 'text', 'required' => true, 'help' => '群机器人 - 自定义机器人 - Webhook'],
                ['name' => 'secret', 'label' => '签名密钥', 'type' => 'password', 'help' => '如开启签名校验，请填写'],
                ['name' => 'events', 'label' => '订阅事件', 'type' => 'text', 'help' => '留空表示全部；多个用逗号分隔'],
            ],
        ];
    }

    public function channel(): string
    {
        return 'im';
    }

    public function send(string $event, array $data, array $message): array
    {
        $url = (string)$this->config('webhook', '');
        if ($url === '') return $this->fail('请配置 Webhook');
        $text = (string)($message['title'] ?? '') . "\n" . (string)($message['content'] ?? '');
        if (!empty($message['url'])) $text .= "\n" . $message['url'];
        $payload = ['msg_type' => 'text', 'content' => ['text' => $text]];
        $secret = (string)$this->config('secret', '');
        if ($secret !== '') {
            $ts = (string)time();
            $payload['timestamp'] = $ts;
            $payload['sign'] = base64_encode(hash_hmac('sha256', $ts . "\n" . $secret, $secret, true));
        }
        $res = $this->postJson($url, $payload);
        if ($res['error'] !== '') return $this->fail('网络错误：' . $res['error']);
        $json = $res['json'] ?? [];
        $code = (int)($json['code'] ?? $json['StatusCode'] ?? 0);
        if ($res['code'] >= 400 || $code !== 0) {
            return $this->fail('飞书返回：' . (string)($json['msg'] ?? $json['StatusMessage'] ?? $res['body']));
        }
        return $this->ok(['msg' => '已发送到飞书']);
    }
};
