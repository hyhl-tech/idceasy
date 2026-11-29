<?php
/**
 * 报表：货源经营概览
 */
return new class extends \plugins\Report {
    public function info(): array
    {
        return [
            'id' => 'supplier', 'title' => '货源经营概览', 'version' => '1.0', 'author' => 'idceasy',
            'description' => '按上游统计产品数、服务数、24 小时失败调用与最近同步时间。',
            'fields' => [],
        ];
    }

    public function render(array $params = []): array
    {
        $rows = \think\Db::table('supplier')->order('id')->select();
        $summary = ['上游数量' => (string)count($rows), '本地服务' => (string)\think\Db::table('supplier_service')->count(),
            '产品映射' => (string)\think\Db::table('supplier_product')->count()];
        $out = [];
        foreach ($rows as $s) {
            $stats = \app\service\Supplier::stats((int)$s['id']);
            $out[] = [
                'name' => $s['name'],
                'driver' => $s['driver'],
                'products' => $stats['products'],
                'services' => $stats['services'],
                'errors' => $stats['errors_24h'],
                'last_sync' => $s['last_sync_at'] ?: '从未',
                'status' => (int)$s['status'] === 1 ? '启用' : '停用',
            ];
        }
        return [
            'title' => '货源经营概览',
            'summary' => [
                ['label' => '上游数量', 'value' => count($rows)],
                ['label' => '本地服务', 'value' => $summary['本地服务']],
                ['label' => '产品映射', 'value' => $summary['产品映射']],
            ],
            'columns' => [
                ['field' => 'name', 'label' => '货源'],
                ['field' => 'driver', 'label' => '驱动'],
                ['field' => 'status', 'label' => '状态'],
                ['field' => 'products', 'label' => '远端产品'],
                ['field' => 'services', 'label' => '本地服务'],
                ['field' => 'errors', 'label' => '24h 失败'],
                ['field' => 'last_sync', 'label' => '最近同步'],
            ],
            'rows' => $out,
        ];
    }
};
