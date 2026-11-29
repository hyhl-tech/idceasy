<?php
/**
 * 挂件：站点数据统计
 */
return new class extends \plugins\Widget {
    public function info(): array
    {
        return [
            'id' => 'stats', 'title' => '站点数据', 'version' => '1.0', 'author' => 'idceasy',
            'description' => '显示客户数、服务数、域名数与工单数。可放在首页或侧边栏。',
            'fields' => [
                ['name' => 'hide_clients', 'label' => '隐藏客户数', 'type' => 'checkbox'],
            ],
        ];
    }

    public function render(array $context = []): string
    {
        $stats = [
            '客户' => (int)\think\Db::table('user')->where('status', 1)->count(),
            '服务' => (int)\think\Db::table('host')->whereIn('status', ['active', 'suspended'])->count(),
            '域名' => (int)\think\Db::table('domain')->where('status', 'active')->count(),
        ];
        if ((string)$this->config('hide_clients', '0') === '1') unset($stats['客户']);
        $html = '<div class="grid grid-' . min(4, max(2, count($stats))) . '" style="margin:0">';
        foreach ($stats as $label => $value) {
            $html .= '<div class="card center"><div class="small muted">' . e($label) . '</div><div style="font-size:26px;font-weight:700;color:var(--ink)">' . number_format($value) . '</div></div>';
        }
        return $html . '</div>';
    }
};
