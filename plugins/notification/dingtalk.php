<?php
/**
 * 钉钉群机器人通知渠道
 */
return new class extends \plugins\Notification {
    public function info(): array
    {
        return [
            'id' => 'dingtalk', 'title' => '钉钉群机器人', 'version' => '1.0', 'author' => 'idceasy',
            'description' => '通过钉钉自定义机器人 Webhook 推送系统事件，支持加签。',
            'fields' => [
                ['name' => 'webhook', 'label' => 'Webhook 地址', 'type' => 'text', 'required' => true],
                ['name' => 'secret', 'label' => '加签密钥（SEC 开头）', 'type' => 'password'],
                ['name' => 'events', 'label' => '订阅事件', 'type' => 'text', 'help' => '留空表示全部'],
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
        $secret = (string)$this->config('secret', '');
        if ($secret !== '') {
            $ts = (string)round(microtime(true) * 1000);
            $sign = base64_encode(hash_hmac('sha256', $ts . "\n" . $secret, $secret, true));
            $url .= (str_contains($url, '?') ? '&' : '?') . 'timestamp=' . $ts . '&sign=' . urlencode($sign);
        }
        $text = (string)($message['title'] ?? '') . "\n" . (string)($message['content'] ?? '');
        if (!empty($message['url'])) $text .= "\n" . $message['url'];
        $res = $this->postJson($url, ['msgtype' => 'text', 'text' => ['content' => $text]]);
        if ($res['error'] !== '') return $this->fail('网络错误：' . $res['error']);
        $json = $res['json'] ?? [];
        if ((int)($json['errcode'] ?? 0) !== 0) {
            return $this->fail('钉钉返回：' . (string)($json['errmsg'] ?? $res['body']));
        }
        return $this->ok(['msg' => '已发送到钉钉']);
    }
};
