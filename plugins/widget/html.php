<?php
/**
 * 挂件：自定义 HTML 区块
 */
return new class extends \plugins\Widget {
    public function info(): array
    {
        return [
            'id' => 'html', 'title' => '自定义 HTML', 'version' => '1.0', 'author' => 'idceasy',
            'description' => '在模板中插入任意可信 HTML，例如活动横幅、客服二维码、合作 Logo。',
            'fields' => [
                ['name' => 'html', 'label' => 'HTML 内容', 'type' => 'textarea', 'help' => '仅在可信内容中使用'],
                ['name' => 'container', 'label' => '使用 container 包裹', 'type' => 'checkbox'],
            ],
        ];
    }

    public function render(array $context = []): string
    {
        $html = (string)$this->config('html', '');
        if ($html === '') return '';
        return (string)$this->config('container', '0') === '1'
            ? '<section class="section"><div class="container">' . $html . '</div></section>'
            : $html;
    }
};
