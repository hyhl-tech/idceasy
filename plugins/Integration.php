<?php
/**
 * 对接插件基类
 *
 * 用于与外部财务 / 面板系统双向同步：
 *   - 客户：pull() / push()
 *   - 产品：pullProducts()（对方作为货源时拉取产品）
 *   - 服务：syncServices() / pushOrder()（订单与服务事件推送）
 *   - 事件：pushEvent()（order.paid、host.provisioned 等）
 *
 * 入站 API 由核心控制器负责；出站由插件实现。
 */
namespace plugins;

require_once __DIR__ . '/PluginBase.php';
require_once __DIR__ . '/Http.php';

abstract class Integration extends PluginBase
{
    use Http;

    /** 连通性测试 */
    public function test(): array
    {
        return ['ok' => false, 'error' => '该对接未实现测试接口'];
    }

    /** 从远端拉取客户，返回 created/skipped/total */
    public function pull(): array
    {
        return ['ok' => false, 'error' => '该对接未实现拉取接口'];
    }

    /** 推送单个客户到远端 */
    public function push(array $user): array
    {
        return ['ok' => false, 'error' => '该对接未实现推送接口'];
    }

    /**
     * 从远端拉取产品（对方作为货源）。
     * 返回：
     *   ['ok'=>true,'products'=>[
     *      ['remote_id'=>'1','name'=>'产品','group'=>'分组','type'=>'host',
     *       'pricing'=>['monthly'=>['price'=>10,'setup_fee'=>0,'currency'=>'CNY']], 'stock'=>0, 'raw'=>[]]
     *   ],'msg'=>'...']
     */
    public function pullProducts(): array
    {
        return ['ok' => false, 'error' => '该对接未实现产品拉取'];
    }

    /** 同步服务状态（本系统主动拉取远端服务状态） */
    public function syncServices(): array
    {
        return ['ok' => false, 'error' => '该对接未实现服务同步'];
    }

    /** 把本系统订单推送到远端（本系统作为货源方向时可选） */
    public function pushOrder(array $order): array
    {
        return ['ok' => false, 'error' => '该对接未实现订单推送'];
    }

    /** 推送事件到远端（webhook 风格） */
    public function pushEvent(string $event, array $data): array
    {
        return ['ok' => false, 'error' => '该对接未实现事件推送'];
    }

    /** 对接概况 */
    public function stats(): array
    {
        return [];
    }

    /** 配置页附加操作按钮：[['label'=>'拉取产品','action'=>'pullProducts','confirm'=>'...']] */
    public function actions(): array
    {
        return [];
    }

    /** 启用后注册钩子 */
    public function boot(): void
    {
    }
}
