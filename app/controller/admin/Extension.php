<?php
/**
 * 后台：插件自定义页面
 * 路由 /admin/ext/{plugin}/{page}，由 addon 的 admin_pages 声明。
 */
namespace app\controller\admin;

use think\HttpException;
use think\Plugin;
use think\Response;

class Extension extends Base
{
    public function index(string $plugin, string $page): Response
    {
        $name = preg_replace('/[^a-zA-Z0-9_\-]/', '', $plugin);
        $slug = preg_replace('/[^a-zA-Z0-9_\-]/', '', $page);
        if (!Plugin::enabled('addon', $name)) throw new HttpException('插件未启用', 404);
        $def = Plugin::adminPage($name, $slug);
        if (!$def) throw new HttpException('插件页面不存在', 404);
        $perm = (string)($def['perm'] ?? 'plugin.view');
        if (!can($perm)) throw new HttpException('无权访问该页面', 403);
        $context = [
            'request' => $this->request,
            'admin' => current_admin(),
            'plugin' => $name,
            'page' => $def,
            'title' => (string)($def['title'] ?? $slug),
        ];
        $result = call_user_func($def['callback'], $context);
        if ($result instanceof Response) return $result;
        if (is_array($result)) return $this->json($result);
        $content = (string)$result;
        return $this->view('embed', [
            'title' => (string)($def['title'] ?? $slug),
            'content' => $content,
        ]);
    }
}
