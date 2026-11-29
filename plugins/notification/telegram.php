<?php
/**
 * Telegram 通知渠道
 */
return new class extends \plugins\Notification {
    public function info(): array
    {
        return [
            'id' => 'telegram', 'title' => 'Telegram', 'version' => '1.0', 'author' => 'idceasy',
            'description' => '通过 Telegram Bot 发送订单、工单、服务等事件通知。',
            'fields' => [
                ['name' => 'bot_token', 'label' => 'Bot Token', 'type' => 'password', 'required' => true, 'help' => '从 @BotFather 获取'],
                ['name' => 'chat_id', 'label' => 'Chat ID', 'type' => 'text', 'required' => true, 'help' => '用户或群组 ID，多个用逗号分隔'],
                ['name' => 'events', 'label' => '订阅事件', 'type' => 'text', 'help' => '留空表示全部；多个用逗号分隔，如 order.paid,ticket.created'],
                ['name' => 'admin_only', 'label' => '仅管理员事件', 'type' => 'checkbox'],
            ],
        ];
    }

    public function channel(): string
    {
        return 'im';
    }

    public function send(string $event, array $data, array $message): array
    {
        if ((string)$this->config('admin_only', '0') === '1' && empty($message['admin'])) {
            return ['ok' => true, 'msg' => '非管理员事件，已跳过'];
        }
        $token = (string)$this->config('bot_token', '');
        $chats = array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)$this->config('chat_id', ''))));
        if ($token === '' || !$chats) return $this->fail('请配置 Bot Token 与 Chat ID');
        $text = (string)($message['title'] ?? '') . "\n" . (string)($message['content'] ?? '');
        if (!empty($message['url'])) $text .= "\n" . $message['url'];
        $failed = 0;
        foreach ($chats as $chat) {
            $res = $this->postJson('https://api.telegram.org/bot' . $token . '/sendMessage', [
                'chat_id' => $chat, 'text' => $text, 'disable_web_page_preview' => true,
            ]);
            if ($res['error'] !== '' || $res['code'] >= 400 || empty($res['json']['ok'])) $failed++;
        }
        return $failed === 0 ? $this->ok(['msg' => '已发送到 ' . count($chats) . ' 个 Telegram 会话'])
            : $this->fail('有 ' . $failed . ' 条发送失败，请查看日志');
    }
};
