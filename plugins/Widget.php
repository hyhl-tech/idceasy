<?php
/**
 * 前台挂件插件基类
 *
 * 挂件可在模板中用 {widget 插件ID} 渲染，也可由 addon 的 widgets 回调提供。
 * render() 返回可信 HTML（不会再被转义）。
 */
namespace plugins;

require_once __DIR__ . '/PluginBase.php';
require_once __DIR__ . '/Http.php';

abstract class Widget extends PluginBase
{
    use Http;

    abstract public function render(array $context = []): string;

    /** 默认上下文：['user'=>?array,'products'=>array,'cartCount'=>int] */
    public function context(): array
    {
        return [
            'user' => function_exists('current_user') ? current_user() : null,
            'cartCount' => function_exists('cart_count') ? cart_count() : 0,
        ];
    }
}
