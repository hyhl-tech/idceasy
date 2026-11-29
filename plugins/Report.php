<?php
/**
 * 后台报表插件基类
 *
 * render() 返回：
 *   [
 *     'title' => '报表标题',
 *     'summary' => [['label'=>'本月收入','value'=>'¥12,000'], ...],
 *     'columns' => [['field'=>'name','label'=>'名称'], ...],
 *     'rows' => [['name'=>'...'], ...],
 *     'html' => '（可选）完全自定义 HTML，优先于表格',
 *   ]
 */
namespace plugins;

require_once __DIR__ . '/PluginBase.php';
require_once __DIR__ . '/Http.php';

abstract class Report extends PluginBase
{
    use Http;

    abstract public function render(array $params = []): array;

    /** 报表筛选字段，供后台渲染 */
    public function filters(): array
    {
        return [];
    }
}
