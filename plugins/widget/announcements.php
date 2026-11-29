<?php
/**
 * 挂件：最新公告
 */
return new class extends \plugins\Widget {
    public function info(): array
    {
        return [
            'id' => 'announcements', 'title' => '最新公告', 'version' => '1.0', 'author' => 'idceasy',
            'description' => '在任意模板中用 {widget announcements} 显示最新公告。',
            'fields' => [
                ['name' => 'limit', 'label' => '显示数量', 'type' => 'number', 'help' => '默认 3'],
                ['name' => 'title', 'label' => '区块标题', 'type' => 'text', 'help' => '留空显示「最新公告」'],
            ],
        ];
    }

    public function render(array $context = []): string
    {
        $limit = max(1, min(20, (int)$this->config('limit', 3)));
        $title = (string)$this->config('title', '最新公告');
        $rows = \think\Db::table('announcement')->where('published', 1)->order('id', 'desc')->limit($limit)->select();
        if (!$rows) return '';
        $html = '<section class="section" style="padding-top:8px"><div class="container">';
        $html .= '<div class="section-head"><div><h2 style="font-size:22px">' . e($title) . '</h2></div><a class="small" href="' . url('/announcements') . '">全部公告</a></div>';
        $html .= '<div class="grid grid-3">';
        foreach ($rows as $row) {
            $html .= '<a class="card" href="' . url('/announcement/' . $row['id']) . '" style="color:inherit">'
                . '<div class="small muted">' . date('Y-m-d', strtotime($row['created_at'])) . '</div>'
                . '<h3 style="font-size:16px;margin:6px 0">' . e($row['title']) . '</h3>'
                . '<p class="small muted" style="margin:0">' . e(mb_substr(strip_tags((string)$row['content']), 0, 70)) . '…</p></a>';
        }
        return $html . '</div></div></section>';
    }
};
