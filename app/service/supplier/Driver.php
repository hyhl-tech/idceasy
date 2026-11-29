<?php
/**
 * 上游货源驱动基类
 *
 * 驱动负责把不同上游（WHMCS / 魔方财务 / 自研系统）的差异收敛为统一契约。
 * 所有方法返回数组，不抛未捕获异常由 Supplier 统一记录。
 */
namespace app\service\supplier;

abstract class Driver
{
    protected array $supplier;
    protected array $config;

    public function __construct(array $supplier)
    {
        $this->supplier = $supplier;
        $cfg = $supplier['config'] ?? [];
        $this->config = is_array($cfg) ? $cfg : (json_decode((string)$cfg, true) ?: []);
    }

    public function supplier(): array
    {
        return $this->supplier;
    }

    public function configValue(string $key, $default = null)
    {
        return array_key_exists($key, $this->config) && $this->config[$key] !== ''
            ? $this->config[$key] : $default;
    }

    abstract public function test(): array;

    /** 拉取产品（统一格式，见 Integration::pullProducts） */
    abstract public function fetchProducts(): array;

    /** 创建上游服务 */
    abstract public function createService(array $mapping, array $params): array;

    /** 服务动作：create/suspend/unsuspend/terminate/password/upgrade/usage/login */
    abstract public function serviceAction(array $service, string $action, array $extra = []): array;

    /** 批量拉取服务状态，返回 [remote_id => data] */
    abstract public function fetchServices(array $services): array;

    /** 续费上游服务 */
    abstract public function renewService(array $service, int $months): array;

    public function fetchService(array $service): array
    {
        $all = $this->fetchServices([$service]);
        $id = (string)($service['remote_id'] ?? '');
        if (isset($all[$id])) return ['ok' => true, 'data' => $all[$id]];
        $first = reset($all);
        return $first ? ['ok' => true, 'data' => $first] : ['ok' => false, 'error' => '上游未返回该服务'];
    }

    public function changePackage(array $service, array $mapping): array
    {
        return ['ok' => false, 'error' => '该上游不支持在线升降配'];
    }

    public function usage(array $service): array
    {
        return ['ok' => false, 'error' => '该上游不提供用量查询'];
    }

    public function loginUrl(array $service): array
    {
        return ['ok' => false, 'error' => '该上游不提供面板单点登录'];
    }

    public function pushOrder(array $order): array
    {
        return ['ok' => false, 'error' => '该上游不支持订单推送'];
    }

    protected function ok(array $data = []): array
    {
        return array_merge(['ok' => true, 'error' => ''], $data);
    }

    protected function fail(string $error, array $data = []): array
    {
        return array_merge(['ok' => false, 'error' => $error], $data);
    }

    /** 本地计费周期 -> 上游周期名 */
    protected function cycleMap(): array
    {
        return [
            'monthly' => 'monthly', 'quarterly' => 'quarterly', 'semiannual' => 'semiannually',
            'annual' => 'annually', 'biennial' => 'biennially', 'triennial' => 'triennially',
            'onetime' => 'onetime',
        ];
    }
}
