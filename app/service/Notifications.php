<?php
/**
 * 通知分发：把系统事件投递到已启用的 notification 插件（Telegram / 飞书 / 钉钉 / Webhook / 短信...）。
 */
namespace app\service;

use think\Db;
use think\Plugin;

class Notifications
{
    public const EVENTS = [
        'order.created' => '新订单',
        'order.paid' => '订单支付成功',
        'order.activated' => '订单开通',
        'invoice.created' => '新账单',
        'invoice.paid' => '账单支付',
        'host.provisioned' => '服务开通成功',
        'host.create_failed' => '服务开通失败',
        'host.suspended' => '服务暂停',
        'host.terminated' => '服务终止',
        'host.renewed' => '服务续费',
        'domain.registered' => '域名注册',
        'domain.expired' => '域名过期',
        'ticket.created' => '新工单',
        'ticket.replied' => '工单回复',
        'user.registered' => '新客户注册',
        'supplier.error' => '上游调用失败',
    ];

    /**
     * 分发事件。message 可传：
     *   ['title'=>'', 'content'=>'', 'url'=>'', 'admin'=>true, 'user'=>[...]]
     */
    public static function dispatch(string $event, array $data = [], array $message = []): array
    {
        $global = trim((string)cfg('notify_events', ''));
        if ($global !== '') {
            $allowed = array_map('trim', explode(',', $global));
            if (!in_array('*', $allowed, true) && !in_array($event, $allowed, true)) return [];
        }
        $title = (string)($message['title'] ?? ($event . ' - ' . cfg('site_name', 'idceasy')));
        $content = (string)($message['content'] ?? '');
        $url = (string)($message['url'] ?? '');
        $payload = [
            'title' => $title, 'content' => $content, 'url' => $url,
            'event' => $event, 'site' => cfg('site_name', 'idceasy'),
            'time' => now(), 'user' => $message['user'] ?? null,
            'admin' => !empty($message['admin']), 'data' => $data,
        ];
        $results = [];
        foreach (Plugin::records() as $row) {
            if ($row['type'] !== 'notification' || (int)$row['status'] !== 1) continue;
            try {
                $plugin = Plugin::make('notification', $row['name'], json_decode((string)$row['config'], true) ?: []);
                if (method_exists($plugin, 'events')) {
                    $events = (array)$plugin->events();
                    if ($events && !in_array($event, $events, true)) continue;
                }
                $cfg = json_decode((string)$row['config'], true) ?: [];
                if (!empty($cfg['events'])) {
                    $allowedEvents = array_map('trim', preg_split('/[\s,;]+/', (string)$cfg['events']));
                    if (!in_array('*', $allowedEvents, true) && !in_array($event, $allowedEvents, true)) continue;
                }
                $res = $plugin->send($event, $data, $payload);
                $ok = !empty($res['ok']);
                self::log($row['name'], $event, (string)($cfg['recipients'] ?? $cfg['chat_id'] ?? ''), $ok,
                    (string)($res['msg'] ?? $res['error'] ?? ''));
                $results[$row['name']] = $res;
            } catch (\Throwable $e) {
                self::log($row['name'], $event, '', false, $e->getMessage());
                log_write('notification', $row['name'] . ' ' . $event . ': ' . $e->getMessage());
            }
        }
        return $results;
    }

    public static function log(string $channel, string $event, string $target, bool $ok, string $message = ''): void
    {
        try {
            Db::table('notification_log')->insert([
                'channel' => $channel, 'event' => $event, 'target' => mb_substr($target, 0, 250),
                'status' => $ok ? 'success' : 'failed', 'message' => $message, 'created_at' => now(),
            ]);
        } catch (\Throwable $e) {}
    }

    public static function recent(int $limit = 50): array
    {
        return Db::table('notification_log')->order('id', 'desc')->limit($limit)->select();
    }
}
