<?php
/**
 * 货源服务器模块
 *
 * 该模块由「货源 / 上游」自动创建服务器节点并注入 supplier:<id>，产品选择模块 supplier 后，
 * 开通、暂停、解除、删除、改密、续费、用量、面板登录都会转交给对应上游驱动。
 * 无需手工配置。
 */
return new class extends \plugins\Server {
    public function info(): array
    {
        return [
            'id' => 'supplier',
            'title' => '上游货源（WHMCS / 魔方财务）',
            'version' => '2.0',
            'author' => 'idceasy',
            'description' => '把服务履约转交给「货源 / 上游」中配置的 WHMCS 或魔方财务，支持开通、暂停、删除、改密、续费、用量与单点登录。',
            'note' => '服务器节点由「货源 / 上游」自动创建，api_key 中保存 supplier:<id>。请不要手工修改。',
            'fields' => [],
        ];
    }

    protected function supplierId(): int
    {
        $raw = (string)$this->config('api_key', '');
        if (preg_match('/^supplier:(\d+)$/', $raw, $m)) return (int)$m[1];
        $id = (int)$this->config('supplier_id', 0);
        if ($id > 0) return $id;
        // 兼容：服务器节点 host 字段保存 supplier id 的情况
        $host = (string)$this->config('host', '');
        if (ctype_digit($host)) return (int)$host;
        return 0;
    }

    protected function requireSupplier(): array
    {
        $id = $this->supplierId();
        if ($id <= 0) return ['ok' => false, 'error' => '服务器节点未绑定货源，请在「货源 / 上游」重新保存对应货源'];
        $supplier = \app\service\Supplier::find($id);
        if (!$supplier) return ['ok' => false, 'error' => '货源不存在或已删除'];
        return ['ok' => true, 'id' => $id, 'supplier' => $supplier];
    }

    public function create(array $params): array
    {
        $ctx = $this->requireSupplier();
        if (!$ctx['ok']) return $ctx;
        $res = \app\service\Supplier::provision((int)$ctx['id'], $params);
        if (empty($res['ok'])) return $res;
        return [
            'ok' => true,
            'remote_id' => (string)($res['remote_id'] ?? ''),
            'username' => (string)($res['username'] ?? ($params['username'] ?? '')),
            'password' => (string)($res['password'] ?? ''),
            'ip' => (string)($res['ip'] ?? ''),
            'pending' => !empty($res['pending']) || str_starts_with((string)($res['remote_id'] ?? ''), 'order:'),
            'msg' => (string)($res['msg'] ?? '上游已受理'),
        ];
    }

    public function suspend(array $params): array
    {
        $ctx = $this->requireSupplier();
        if (!$ctx['ok']) return $ctx;
        return \app\service\Supplier::serviceAction((int)($params['host_id'] ?? 0), 'suspend');
    }

    public function unsuspend(array $params): array
    {
        $ctx = $this->requireSupplier();
        if (!$ctx['ok']) return $ctx;
        return \app\service\Supplier::serviceAction((int)($params['host_id'] ?? 0), 'unsuspend');
    }

    public function terminate(array $params): array
    {
        $ctx = $this->requireSupplier();
        if (!$ctx['ok']) return $ctx;
        return \app\service\Supplier::serviceAction((int)($params['host_id'] ?? 0), 'terminate');
    }

    public function changePassword(array $params, string $password): array
    {
        $ctx = $this->requireSupplier();
        if (!$ctx['ok']) return $ctx;
        return \app\service\Supplier::serviceAction((int)($params['host_id'] ?? 0), 'password', ['password' => $password]);
    }

    public function changePackage(array $params): array
    {
        $ctx = $this->requireSupplier();
        if (!$ctx['ok']) return $ctx;
        return \app\service\Supplier::serviceAction((int)($params['host_id'] ?? 0), 'upgrade', ['cycle' => $params['cycle'] ?? 'monthly']);
    }

    public function renew(array $params, int $months = 1): array
    {
        $ctx = $this->requireSupplier();
        if (!$ctx['ok']) return $ctx;
        return \app\service\Supplier::renew((int)($params['host_id'] ?? 0), $months);
    }

    public function cancel(array $params, string $reason = ''): array
    {
        $ctx = $this->requireSupplier();
        if (!$ctx['ok']) return $ctx;
        return \app\service\Supplier::serviceAction((int)($params['host_id'] ?? 0), 'suspend', ['reason' => $reason ?: '客户取消']);
    }

    public function power(array $params, string $action): array
    {
        return ['ok' => false, 'error' => '上游货源模块不直接支持电源操作，请在面板中操作'];
    }

    public function usage(array $params): array
    {
        $ctx = $this->requireSupplier();
        if (!$ctx['ok']) return $ctx;
        return \app\service\Supplier::usage((int)($params['host_id'] ?? 0));
    }

    public function loginUrl(array $params): array
    {
        $ctx = $this->requireSupplier();
        if (!$ctx['ok']) return $ctx;
        return \app\service\Supplier::loginUrl((int)($params['host_id'] ?? 0));
    }

    public function test(): array
    {
        $ctx = $this->requireSupplier();
        if (!$ctx['ok']) return $ctx;
        return \app\service\Supplier::test((int)$ctx['id']);
    }
};
