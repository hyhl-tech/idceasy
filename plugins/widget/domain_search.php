<?php
/**
 * 挂件：域名搜索框
 */
return new class extends \plugins\Widget {
    public function info(): array
    {
        return [
            'id' => 'domain_search', 'title' => '域名搜索', 'version' => '1.0', 'author' => 'idceasy',
            'description' => '嵌入一个域名查询表单，提交到 /domains/search。',
            'fields' => [
                ['name' => 'title', 'label' => '标题', 'type' => 'text'],
                ['name' => 'placeholder', 'label' => '占位文字', 'type' => 'text'],
            ],
        ];
    }

    public function render(array $context = []): string
    {
        $title = (string)$this->config('title', '找一个好域名');
        $placeholder = (string)$this->config('placeholder', '输入域名，如 example.com');
        return '<section class="section"><div class="container"><div class="card" style="padding:28px">'
            . '<h2 style="font-size:24px;margin-bottom:14px">' . e($title) . '</h2>'
            . '<form method="get" action="' . url('/domains/search') . '" class="flex" style="gap:10px;flex-wrap:wrap">'
            . '<input type="text" name="keyword" placeholder="' . e($placeholder) . '" style="flex:1;min-width:220px" required>'
            . '<button class="btn btn-primary" type="submit">查询</button></form></div></div></section>';
    }
};
