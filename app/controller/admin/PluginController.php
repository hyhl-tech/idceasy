<?php
/**
 * 后台：插件管理
 */
namespace app\controller\admin;

use think\Db;
use think\Plugin;
use think\Response;

class PluginController extends Base
{
    protected string $perm = 'plugin';

    public function index(): Response
    {
        $types = [
            'registrar' => '域名注册商', 'gateway' => '支付网关',
            'server' => '服务器 / 主机模块', 'integration' => '对接（财务 / 面板）',
            'notification' => '通知渠道', 'widget' => '前台挂件', 'report' => '后台报表',
            'addon' => '扩展插件（钩子 / 路由 / 页面）',
        ];
        $data = array_fill_keys(array_keys($types), []);
        foreach ($types as $type => $label) {
            foreach (Plugin::discover($type, true) as $id => $info) {
                $record = Plugin::record($type, $id);
                $info['id'] = $id;
                $info['type'] = $type;
                $info['enabled'] = $record ? (int)$record['status'] === 1 : false;
                $info['installed'] = (bool)$record;
                $info['config'] = $record ? (json_decode((string)$record['config'], true) ?: []) : [];
                $info['dir'] = Plugin::isDirPlugin($type, $id);
                $data[$type][] = $info;
            }
        }
        return $this->view('plugin_list', compact('types', 'data'));
    }

    public function config(string $type, string $name): Response
    {
        $this->validate($type, $name);
        $info = Plugin::discover($type)[$name] ?? null;
        if (!$info) return $this->error('插件不存在', admin_url('/plugins'));
        $record = Plugin::record($type, $name);
        $config = $record ? (json_decode((string)$record['config'], true) ?: []) : [];
        $fields = $info['fields'] ?? [];
        $requirements = '';
        $actions = [];
        try {
            $obj = Plugin::make($type, $name);
            if (method_exists($obj, 'checkRequirements')) $requirements = (string)$obj->checkRequirements();
            if ($type === 'integration' && method_exists($obj, 'actions')) $actions = (array)$obj->actions();
        } catch (\Throwable $e) {
            $requirements = $e->getMessage();
        }

        if ($this->request->isPost()) {
            if ($requirements !== '') return $this->error('插件运行条件不满足：' . $requirements);
            $new = $config;
            foreach ($fields as $field) {
                $key = $field['name'];
                $ftype = (string)($field['type'] ?? 'text');
                if ($ftype === 'info' || $ftype === 'hidden') {
                    if ($ftype === 'hidden') $new[$key] = (string)$this->request->param($key, $new[$key] ?? '');
                    continue;
                }
                if ($ftype === 'password') {
                    $value = (string)$this->request->param($key);
                    if ($value !== '') $new[$key] = $value;
                    continue;
                }
                if ($ftype === 'checkbox') {
                    $new[$key] = $this->request->bool($key) ? '1' : '0';
                    continue;
                }
                if ($ftype === 'multiselect') {
                    $value = (array)$this->request->param($key, []);
                    $new[$key] = implode(',', array_map('strval', $value));
                    continue;
                }
                $new[$key] = (string)$this->request->param($key, $new[$key] ?? ($field['default'] ?? ''));
            }
            $new['_enabled'] = $this->request->bool('enabled') ? '1' : '0';
            Plugin::saveConfig($type, $name, $new);
            Plugin::toggle($type, $name, $this->request->bool('enabled'));
            $this->logAction('配置插件', ['type' => $type, 'name' => $name]);
            return $this->success('插件配置已保存', admin_url('/plugins'));
        }
        return $this->view('plugin_config', compact('type', 'name', 'info', 'config', 'fields', 'record', 'requirements', 'actions'));
    }

    public function toggle(string $type, string $name): Response
    {
        $this->validate($type, $name);
        if (!$this->request->isPost()) return $this->redirect(admin_url('/plugins'));
        $record = Plugin::record($type, $name);
        $on = $record ? (int)$record['status'] !== 1 : true;
        Plugin::toggle($type, $name, $on);
        $this->logAction('切换插件', ['type' => $type, 'name' => $name, 'enabled' => $on]);
        return $this->success($on ? '插件已启用' : '插件已停用');
    }

    public function test(string $type, string $name): Response
    {
        $this->validate($type, $name);
        if (!$this->request->isPost()) return $this->redirect(admin_url('/plugins'));
        if ($type === 'addon') return $this->success('扩展插件随请求加载，无需单独测试');
        if (!in_array($type, Plugin::TYPES, true)) return $this->error('不支持的插件类型');
        $record = Plugin::record($type, $name);
        $back = admin_url('/plugin/' . $type . '/' . $name);
        if (!$record) return $this->error('请先保存配置并启用插件', $back);
        try {
            $plugin = Plugin::make($type, $name, json_decode((string)$record['config'], true) ?: []);
            if ($type === 'widget') {
                $html = (string)$plugin->render([]);
                $res = ['ok' => true, 'msg' => '挂件渲染正常，输出 ' . strlen($html) . ' 字节'];
            } elseif ($type === 'report') {
                $data = $plugin->render([]);
                $res = ['ok' => true, 'msg' => '报表渲染正常，返回 ' . count($data['rows'] ?? []) . ' 行'];
            } elseif ($type === 'notification') {
                $res = $plugin->test();
            } else {
                $res = $plugin->test();
            }
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'error' => $e->getMessage()];
        }
        $this->logAction('测试插件', ['type' => $type, 'name' => $name, 'result' => $res]);
        return !empty($res['ok'])
            ? $this->success($res['msg'] ?? '测试通过', $back)
            : $this->error($res['error'] ?? '测试失败', $back);
    }

    /** 对接插件：从远端拉取数据 */
    public function sync(string $type, string $name): Response
    {
        $this->validate($type, $name);
        if ($type !== 'integration' || !$this->request->isPost()) {
            return $this->error('不支持的操作');
        }
        $record = Plugin::record($type, $name);
        $back = admin_url('/plugin/' . $type . '/' . $name);
        if (!$record || (int)$record['status'] !== 1) return $this->error('请先保存配置并启用该对接', $back);
        try {
            $plugin = Plugin::make($type, $name, json_decode((string)$record['config'], true) ?: []);
            $res = $plugin->pull();
        } catch (\Throwable $e) {
            return $this->error('同步失败：' . $e->getMessage(), $back);
        }
        $this->logAction('对接同步', ['type' => $type, 'name' => $name, 'result' => $res['msg'] ?? '']);
        if (empty($res['ok'])) return $this->error($res['error'] ?? '同步失败', $back);
        return $this->success($res['msg'] ?? '同步完成', $back);
    }

    /** 对接插件的扩展动作：pullProducts / syncServices / pushOrder / 自定义 */
    public function action(string $type, string $name): Response
    {
        $this->validate($type, $name);
        if (!$this->request->isPost()) return $this->redirect(admin_url('/plugins'));
        $record = Plugin::record($type, $name);
        $back = admin_url('/plugin/' . $type . '/' . $name);
        if (!$record || (int)$record['status'] !== 1) return $this->error('请先保存配置并启用该插件', $back);
        $action = (string)$this->request->param('do', '');
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $action)) return $this->error('无效动作', $back);
        try {
            $plugin = Plugin::make($type, $name, json_decode((string)$record['config'], true) ?: []);
            if (!method_exists($plugin, $action)) return $this->error('插件未实现动作：' . $action, $back);
            $res = $plugin->{$action}();
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'error' => $e->getMessage()];
        }
        $this->logAction('插件动作', ['type' => $type, 'name' => $name, 'action' => $action, 'result' => $res]);
        return !empty($res['ok']) ? $this->success((string)($res['msg'] ?? '操作完成'), $back)
            : $this->error((string)($res['error'] ?? '操作失败'), $back);
    }

    /** 上传 zip 插件包 */
    public function install(): Response
    {
        if (!$this->request->isPost()) return $this->redirect(admin_url('/plugins'));
        if (!can('plugin.install')) return $this->error('无权安装插件');
        $type = (string)$this->request->param('type', 'addon');
        if (!in_array($type, Plugin::TYPES, true)) return $this->error('无效插件类型');
        $file = $this->request->file('package');
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return $this->error('请选择 zip 插件包');
        if (($file['size'] ?? 0) > 20 * 1024 * 1024) return $this->error('插件包不能超过 20MB');
        if (!is_uploaded_file($file['tmp_name'])) return $this->error('上传失败');
        $tmp = DATA_PATH . '/cache/upload_' . bin2hex(random_bytes(4)) . '.zip';
        if (!@move_uploaded_file($file['tmp_name'], $tmp)) return $this->error('无法保存上传文件');
        $res = Plugin::installArchive($tmp, $type);
        @unlink($tmp);
        if (empty($res['ok'])) return $this->error('安装失败：' . ($res['error'] ?? ''));
        $this->logAction('安装插件', ['type' => $type, 'id' => $res['id']]);
        return $this->success('插件「' . $res['title'] . '」已安装，请配置并启用', admin_url('/plugin/' . $type . '/' . $res['id']));
    }

    public function delete(string $type, string $name): Response
    {
        $this->validate($type, $name);
        if (!$this->request->isPost()) return $this->redirect(admin_url('/plugins'));
        if (!can('plugin.delete')) return $this->error('无权删除插件');
        $record = Plugin::record($type, $name);
        if ($record && (int)$record['status'] === 1) Plugin::toggle($type, $name, false);
        $entry = Plugin::entry($type, $name);
        if (Plugin::isDirPlugin($type, $name)) {
            $dir = dirname($entry);
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($dir);
        } elseif (is_file($entry)) {
            @unlink($entry);
        }
        \think\Db::table('plugin')->where(['type' => $type, 'name' => $name])->delete();
        Plugin::discover($type, true);
        $this->logAction('删除插件', ['type' => $type, 'name' => $name]);
        return $this->success('插件已删除', admin_url('/plugins'));
    }

    protected function validate(string $type, string $name): void
    {
        if (!in_array($type, Plugin::TYPES, true)) throw new \think\HttpException('无效插件类型', 404);
        if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $name)) throw new \think\HttpException('无效插件名称', 404);
    }
}
