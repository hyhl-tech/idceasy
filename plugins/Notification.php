<?php
/**
 * 通知渠道插件基类
 *
 * 用于把系统事件（新订单、支付成功、工单、服务暂停、域名到期...）发送到短信、Telegram、
 * 飞书、钉钉、企业微信、Webhook 等渠道。Email 由核心 Mailer 负责，无需重复实现。
 *
 * send() 返回：
 *   ['ok' => true, 'msg' => '已发送']
 *   ['ok' => false, 'error' => '失败原因']
 */
namespace plugins;

require_once __DIR__ . '/PluginBase.php';
require_once __DIR__ . '/Http.php';

abstract class Notification extends PluginBase
{
    use Http;

    /**
     * @param string $event  事件名，如 order.paid
     * @param array  $data   事件数据
     * @param array  $message ['title'=>'', 'content'=>'', 'url'=>'', 'user'=>[], 'admin'=>bool]
     */
    abstract public function send(string $event, array $data, array $message): array;

    /** 该渠道支持的事件；返回空数组表示全部事件 */
    public function events(): array
    {
        return [];
    }

    /** 渠道类型：sms / im / webhook / email / other */
    public function channel(): string
    {
        return 'other';
    }

    /** 发送测试消息 */
    public function test(): array
    {
        return $this->send('test', [], [
            'title' => 'idceasy 测试通知',
            'content' => '这是一条来自 idceasy 的测试通知，渠道配置正常。',
        ]);
    }

    protected function recipients(): array
    {
        $raw = (string)$this->config('recipients', '');
        return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $raw)), fn($v) => $v !== ''));
    }
}
