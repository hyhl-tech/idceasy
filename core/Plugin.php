<?php
/**
 * idceasy - 插件内核
 *
 * 支持两类插件形态：
 *   1. 单文件：/plugins/{type}/{id}.php         （文件 return 对象；addon 返回数组）
 *   2. 目录：  /plugins/{type}/{id}/plugin.php  （可附带 assets/、views/ 等资源）
 *
 * 插件类型：
 *   registrar     域名注册商
 *   gateway       支付网关
 *   server        主机 / 服务器模块
 *   integration   财务 / 面板双向对接
 *   notification  通知渠道（短信、Telegram、飞书、钉钉、Webhook...）
 *   widget        前台挂件 / 区块
 *   report        后台报表
 *   addon         钩子扩展（可注册路由、后台页面、菜单、挂件、过滤器）
 *
 * 设计原则：核心只提供稳定契约，业务能力尽可能通过插件扩展。
 */
namespace think;

class Plugin
{
    public const TYPES = ['registrar', 'gateway', 'server', 'integration', 'notification', 'widget', 'report', 'addon'];

    /** 内置事件目录（供后台与文档展示，插件可自由新增事件） */
    public const EVENTS = [
        'app.boot' => '应用启动后',
        'view.render' => '模板渲染完成（过滤器）',
        'nav.menu' => '前台导航（过滤器）',
        'admin.menu' => '后台菜单（过滤器）',
        'user.registered' => '客户注册',
        'user.login' => '客户登录',
        'user.logout' => '客户退出',
        'user.updated' => '客户资料更新',
        'user.password_changed' => '客户修改密码',
        'user.deleted' => '客户删除',
        'cart.added' => '加入购物车',
        'order.created' => '订单创建',
        'order.paid' => '订单支付',
        'order.activated' => '订单开通完成',
        'order.status_changed' => '订单状态变更',
        'order.cancelled' => '订单取消',
        'invoice.created' => '账单创建',
        'invoice.paid' => '账单支付',
        'invoice.refunded' => '账单退款',
        'invoice.cancelled' => '账单取消',
        'host.created' => '服务创建',
        'host.provisioned' => '服务开通成功',
        'host.create_failed' => '服务开通失败',
        'host.suspended' => '服务暂停',
        'host.unsuspended' => '服务解除暂停',
        'host.terminated' => '服务终止',
        'host.renewed' => '服务续费',
        'host.upgraded' => '服务升级',
        'host.password_changed' => '服务改密',
        'host.cancel_requested' => '客户申请取消服务',
        'domain.registered' => '域名注册',
        'domain.renewed' => '域名续费',
        'domain.transferred' => '域名转入',
        'domain.synced' => '域名同步',
        'domain.ns_changed' => '域名 NS 修改',
        'domain.dns_changed' => '域名 DNS 修改',
        'domain.expired' => '域名过期',
        'domain.register_failed' => '域名注册失败',
        'ticket.created' => '工单创建',
        'ticket.replied' => '工单回复',
        'ticket.closed' => '工单关闭',
        'affiliate.commission' => '推广佣金',
        'balance.changed' => '余额变更',
        'supplier.product.pulled' => '拉取上游产品',
        'supplier.service.created' => '上游服务创建',
        'supplier.service.synced' => '上游服务同步',
        'supplier.error' => '上游调用失败',
        'admin.login' => '管理员登录',
        'admin.setting.saved' => '后台设置保存',
        'cron.run' => '定时任务',
    ];

    protected static array $instances = [];
    protected static array $discovered = [];
    /** @var array<string, array<int, callable[]>> */
    protected static array $hooks = [];
    /** @var array<string, array<int, callable[]>> */
    protected static array $filters = [];
    protected static ?array $records = null;
    protected static bool $booted = false;
    protected static array $addons = [];
    protected static array $pluginRoutes = [];
    protected static array $adminPages = [];
    protected static array $adminMenus = [];
    protected static array $widgets = [];
    protected static array $assets = [];

    /* ------------------------------------------------------------------
     * 启动
     * ------------------------------------------------------------------ */
    public static function boot(): void
    {
        if (self::$booted) return;
        self::$booted = true;
        try {
            $records = self::records();
        } catch (\Throwable $e) {
            return;
        }
        foreach ($records as $row) {
            if ($row['type'] !== 'addon' || (int)$row['status'] !== 1) continue;
            $entry = self::entry('addon', $row['name']);
            if (!is_file($entry)) continue;
            try {
                $def = require $entry;
                if (!is_array($def)) continue;
                self::$addons[$row['name']] = $def;
                $config = self::config('addon', $row['name']);
                foreach (($def['hooks'] ?? []) as $event => $callback) {
                    if (is_array($callback) && isset($callback[0]) && is_callable($callback[0])) {
                        self::listen($event, $callback[0], (int)($callback[1] ?? 10));
                    } elseif (is_callable($callback)) {
                        self::listen($event, $callback);
                    }
                }
                foreach (($def['filters'] ?? []) as $event => $callback) {
                    if (is_array($callback) && isset($callback[0]) && is_callable($callback[0])) {
                        self::listenFilter($event, $callback[0], (int)($callback[1] ?? 10));
                    } elseif (is_callable($callback)) {
                        self::listenFilter($event, $callback);
                    }
                }
                foreach ((array)($def['routes'] ?? []) as $route) {
                    if (is_array($route) && isset($route['path'], $route['callback']) && is_callable($route['callback'])) {
                        self::$pluginRoutes[] = $route;
                    }
                }
                foreach ((array)($def['admin_pages'] ?? []) as $page) {
                    if (is_array($page) && isset($page['slug'], $page['callback']) && is_callable($page['callback'])) {
                        $page['plugin'] = $row['name'];
                        self::$adminPages[$row['name']][(string)$page['slug']] = $page;
                        if (!empty($page['menu'])) {
                            self::$adminMenus[] = [
                                'group' => (string)($page['group'] ?? '扩展'),
                                'title' => (string)($page['title'] ?? $page['slug']),
                                'url' => admin_url('/ext/' . $row['name'] . '/' . $page['slug']),
                                'perm' => (string)($page['perm'] ?? 'plugin.view'),
                                'icon' => (string)($page['icon'] ?? 'plug'),
                            ];
                        }
                    }
                }
                foreach ((array)($def['admin_menu'] ?? []) as $menu) {
                    if (is_array($menu) && isset($menu['title'], $menu['url'])) {
                        self::$adminMenus[] = $menu + ['group' => '扩展', 'perm' => 'plugin.view'];
                    }
                }
                foreach ((array)($def['widgets'] ?? []) as $id => $callback) {
                    if (is_callable($callback)) self::$widgets[(string)$id] = $callback;
                }
                foreach ((array)($def['assets'] ?? []) as $area => $files) {
                    foreach ((array)$files as $file) {
                        self::$assets[$area][] = self::assetUrl('addon', $row['name'], (string)$file);
                    }
                }
                if (isset($def['boot']) && is_callable($def['boot'])) {
                    call_user_func($def['boot'], $config);
                }
            } catch (\Throwable $e) {
                self::logError('加载扩展插件失败: ' . $row['name'], $e);
            }
        }
        foreach ($records as $row) {
            if ($row['type'] !== 'integration' || (int)$row['status'] !== 1) continue;
            try {
                $obj = self::make('integration', $row['name'], self::config('integration', $row['name']));
                if (method_exists($obj, 'boot')) $obj->boot();
            } catch (\Throwable $e) {
                self::logError('加载对接插件失败: ' . $row['name'], $e);
            }
        }
    }

    /** 在核心路由加载完成后注册插件路由 */
    public static function registerRoutes(): void
    {
        foreach (self::$pluginRoutes as $route) {
            $method = strtoupper((string)($route['method'] ?? 'GET'));
            $opts = [
                'csrf' => (bool)($route['csrf'] ?? true),
                'auth' => $route['auth'] ?? null,
                'plugin' => true,
            ];
            $add = function (string $m) use ($route, $opts) {
                Router::register($m, (string)$route['path'], $route['callback'], $opts);
            };
            if ($method === 'ANY') $add('ANY');
            elseif (in_array($method, ['GET', 'POST', 'PUT', 'DELETE', 'PATCH'], true)) $add($method);
            else $add('ANY');
        }
    }

    /* ------------------------------------------------------------------
     * 发现与实例
     * ------------------------------------------------------------------ */
    public static function file(string $type, string $id): string
    {
        return self::entry($type, $id);
    }

    /** 插件入口文件：目录插件优先 plugin.php，其次 {id}.php */
    public static function entry(string $type, string $id): string
    {
        $type = preg_replace('/[^a-zA-Z0-9_\-]/', '', $type);
        $id = preg_replace('/[^a-zA-Z0-9_\-]/', '', $id);
        $dir = PLUGIN_PATH . '/' . $type . '/' . $id;
        if (is_dir($dir)) {
            foreach (['plugin.php', 'main.php', 'index.php'] as $name) {
                if (is_file($dir . '/' . $name)) return $dir . '/' . $name;
            }
        }
        return PLUGIN_PATH . '/' . $type . '/' . $id . '.php';
    }

    public static function isDirPlugin(string $type, string $id): bool
    {
        return is_dir(PLUGIN_PATH . '/' . $type . '/' . preg_replace('/[^a-zA-Z0-9_\-]/', '', $id));
    }

    /** 扫描目录，返回 [id => info] */
    public static function discover(string $type, bool $refresh = false): array
    {
        if (isset(self::$discovered[$type]) && !$refresh) return self::$discovered[$type];
        $out = [];
        $files = [];
        foreach ((array)glob(PLUGIN_PATH . '/' . $type . '/*.php') as $file) {
            $id = basename($file, '.php');
            if ($id !== '' && !str_starts_with($id, '_')) $files[$id] = $file;
        }
        foreach ((array)glob(PLUGIN_PATH . '/' . $type . '/*', GLOB_ONLYDIR) as $dir) {
            $id = basename($dir);
            if ($id === '' || str_starts_with($id, '_')) continue;
            foreach (['plugin.php', 'main.php', 'index.php'] as $name) {
                if (is_file($dir . '/' . $name)) { $files[$id] = $dir . '/' . $name; break; }
            }
        }
        ksort($files);
        foreach ($files as $id => $file) {
            try {
                if ($type === 'addon') {
                    $def = require $file;
                    if (is_array($def) && isset($def['info'])) $out[$id] = $def['info'] + ['id' => $id];
                    elseif (is_array($def)) $out[$id] = $def + ['id' => $id];
                } else {
                    $obj = require $file;
                    if (is_object($obj) && method_exists($obj, 'info')) {
                        $info = $obj->info();
                        $info['id'] = $info['id'] ?? $id;
                        $out[$id] = $info;
                    }
                }
            } catch (\Throwable $e) {
                $out[$id] = ['id' => $id, 'title' => $id, 'version' => '-', 'error' => $e->getMessage()];
            }
        }
        self::$discovered[$type] = $out;
        return $out;
    }

    public static function info(string $type, string $id): ?array
    {
        return self::discover($type)[$id] ?? null;
    }

    /** 取得插件实例（自动注入配置） */
    public static function make(string $type, string $id, ?array $config = null)
    {
        $key = $type . ':' . $id;
        if (!isset(self::$instances[$key])) {
            $file = self::entry($type, $id);
            if (!is_file($file)) throw new \RuntimeException('插件不存在: ' . $key);
            $obj = require $file;
            if (!is_object($obj)) throw new \RuntimeException('插件格式错误: ' . $key);
            self::$instances[$key] = $obj;
        }
        $obj = self::$instances[$key];
        if ($config !== null && method_exists($obj, 'setConfig')) $obj->setConfig($config);
        return $obj;
    }

    public static function records(bool $refresh = false): array
    {
        if (self::$records === null || $refresh) {
            $rows = Db::table('plugin')->order('type')->order('name')->select();
            self::$records = [];
            foreach ($rows as $r) self::$records[$r['type'] . ':' . $r['name']] = $r;
        }
        return array_values(self::$records);
    }

    public static function record(string $type, string $name): ?array
    {
        if (self::$records === null) {
            try { self::records(); } catch (\Throwable $e) { return null; }
        }
        return self::$records[$type . ':' . $name] ?? null;
    }

    public static function enabled(string $type, string $name): bool
    {
        $r = self::record($type, $name);
        return $r && (int)$r['status'] === 1;
    }

    public static function config(string $type, string $name): array
    {
        $r = self::record($type, $name);
        $cfg = $r ? json_decode((string)$r['config'], true) : [];
        return is_array($cfg) ? $cfg : [];
    }

    public static function saveConfig(string $type, string $name, array $config): void
    {
        $json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $exists = Db::table('plugin')->where(['type' => $type, 'name' => $name])->find();
        $info = self::discover($type)[$name] ?? ['title' => $name, 'version' => '1.0'];
        if ($exists) {
            Db::table('plugin')->where('id', $exists['id'])->update([
                'config' => $json, 'title' => $info['title'] ?? $exists['title'],
                'version' => $info['version'] ?? $exists['version'], 'updated_at' => now(),
            ]);
        } else {
            Db::table('plugin')->insert([
                'type' => $type, 'name' => $name, 'title' => $info['title'] ?? $name,
                'version' => $info['version'] ?? '1.0', 'status' => 0, 'config' => $json,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        self::$records = null;
    }

    public static function toggle(string $type, string $name, bool $on): void
    {
        $row = Db::table('plugin')->where(['type' => $type, 'name' => $name])->find();
        if (!$row) {
            self::saveConfig($type, $name, []);
            $row = Db::table('plugin')->where(['type' => $type, 'name' => $name])->find();
        }
        if (!$row) return;
        Db::table('plugin')->where('id', $row['id'])->update(['status' => $on ? 1 : 0, 'updated_at' => now()]);
        self::$records = null;
        $entry = self::entry($type, $name);
        if (!is_file($entry)) return;
        try {
            if ($type === 'addon') {
                $def = require $entry;
                if (!is_array($def)) return;
                $fn = $on ? ($def['install'] ?? null) : ($def['uninstall'] ?? null);
                if (is_callable($fn)) $fn();
            } else {
                $obj = self::make($type, $name);
                $fn = $on ? (method_exists($obj, 'install') ? [$obj, 'install'] : null)
                    : (method_exists($obj, 'uninstall') ? [$obj, 'uninstall'] : null);
                if (is_callable($fn)) call_user_func($fn);
            }
        } catch (\Throwable $e) {
            self::logError('插件生命周期失败: ' . $name, $e);
        }
    }

    /* ------------------------------------------------------------------
     * 钩子与过滤器
     * ------------------------------------------------------------------ */
    public static function listen(string $event, callable $callback, int $priority = 10): void
    {
        self::$hooks[$event][$priority][] = $callback;
        ksort(self::$hooks[$event]);
    }

    public static function listenFilter(string $event, callable $callback, int $priority = 10): void
    {
        self::$filters[$event][$priority][] = $callback;
        ksort(self::$filters[$event]);
    }

    /** 触发钩子，回调返回值会被收集 */
    public static function hook(string $event, ...$args): array
    {
        $results = [];
        foreach (self::$hooks[$event] ?? [] as $callbacks) {
            foreach ($callbacks as $cb) {
                try {
                    $results[] = $cb(...$args);
                } catch (\Throwable $e) {
                    self::logError('钩子执行失败 [' . $event . ']', $e);
                }
            }
        }
        return $results;
    }

    /** 过滤器：逐个回调修改 $value 并返回最终值 */
    public static function filter(string $event, $value, ...$args)
    {
        foreach (self::$filters[$event] ?? [] as $callbacks) {
            foreach ($callbacks as $cb) {
                try {
                    $result = $cb($value, ...$args);
                    if ($result !== null) $value = $result;
                } catch (\Throwable $e) {
                    self::logError('过滤器执行失败 [' . $event . ']', $e);
                }
            }
        }
        return $value;
    }

    public static function has(string $event): bool
    {
        return !empty(self::$hooks[$event]) || !empty(self::$filters[$event]);
    }

    public static function events(): array
    {
        $events = self::EVENTS;
        foreach (self::$hooks as $event => $_) if (!isset($events[$event])) $events[$event] = '插件自定义事件';
        foreach (self::$filters as $event => $_) {
            $events[$event] = ($events[$event] ?? '') !== '' ? ($events[$event] . '（过滤器）') : '插件自定义过滤器';
        }
        ksort($events);
        return $events;
    }

    /* ------------------------------------------------------------------
     * 扩展点：后台页面 / 菜单 / 挂件 / 资源
     * ------------------------------------------------------------------ */
    public static function addons(): array
    {
        return self::$addons;
    }

    public static function addon(string $id): ?array
    {
        return self::$addons[$id] ?? null;
    }

    public static function adminPages(): array
    {
        return self::$adminPages;
    }

    public static function adminPage(string $plugin, string $slug): ?array
    {
        return self::$adminPages[$plugin][$slug] ?? null;
    }

    public static function adminMenu(): array
    {
        return self::$adminMenus;
    }

    public static function widget(string $id, array $context = []): string
    {
        try {
            if (isset(self::$widgets[$id])) {
                return (string)call_user_func(self::$widgets[$id], $context);
            }
            if (self::enabled('widget', $id)) {
                $obj = self::make('widget', $id, self::config('widget', $id));
                if (method_exists($obj, 'render')) return (string)$obj->render($context);
            }
        } catch (\Throwable $e) {
            self::logError('挂件渲染失败: ' . $id, $e);
        }
        return '';
    }

    public static function widgets(): array
    {
        $out = [];
        foreach (self::records() as $row) {
            if ($row['type'] === 'widget' && (int)$row['status'] === 1) $out[$row['name']] = $row['title'] ?: $row['name'];
        }
        foreach (self::$widgets as $id => $_) $out[$id] = $out[$id] ?? $id;
        return $out;
    }

    public static function assets(string $area = 'front'): array
    {
        $out = self::$assets[$area] ?? [];
        foreach (self::$assets as $key => $files) {
            if ($key === $area . '_css' || $key === $area . '_js' || $key === $area . '_head') {
                $out = array_merge($out, $files);
            }
        }
        return array_values(array_unique($out));
    }

    public static function assetUrl(string $type, string $id, string $file): string
    {
        $file = ltrim(str_replace('\\', '/', $file), '/');
        if (str_contains($file, '..')) return '';
        $base = rtrim(Request::instance()->base(), '/');
        $dir = PLUGIN_PATH . '/' . $type . '/' . $id . '/' . $file;
        $ver = is_file($dir) ? (string)filemtime($dir) : '1';
        return $base . '/plugins/' . $type . '/' . $id . '/' . $file . '?v=' . $ver;
    }

    /* ------------------------------------------------------------------
     * 插件安装包
     * ------------------------------------------------------------------ */
    /**
     * 安装 zip 插件包。包内应包含 plugin.php（或单个 {id}.php），可附带 assets/ 等。
     * @return array{ok:bool,error?:string,type?:string,id?:string,title?:string,path?:string}
     */
    public static function installArchive(string $zipFile, string $type): array
    {
        if (!in_array($type, self::TYPES, true)) return ['ok' => false, 'error' => '无效插件类型'];
        if (!class_exists('ZipArchive')) return ['ok' => false, 'error' => '服务器未启用 zip 扩展，无法解压插件包'];
        $zip = new \ZipArchive();
        if ($zip->open($zipFile) !== true) return ['ok' => false, 'error' => '无法打开压缩包'];
        $tmp = DATA_PATH . '/cache/plugin_' . bin2hex(random_bytes(6));
        if (!is_dir($tmp) && !@mkdir($tmp, 0755, true)) {
            $zip->close();
            return ['ok' => false, 'error' => '无法创建临时目录'];
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false) continue;
            $name = str_replace('\\', '/', $name);
            if (str_contains($name, '..') || str_starts_with($name, '/')) continue;
            $zip->extractTo($tmp, $name);
        }
        $zip->close();

        $entry = null;
        foreach (['plugin.php', 'main.php'] as $candidate) {
            if (is_file($tmp . '/' . $candidate)) { $entry = $tmp . '/' . $candidate; break; }
        }
        if ($entry === null && is_file($tmp . '/' . basename($zipFile, '.zip') . '.php')) {
            $entry = $tmp . '/' . basename($zipFile, '.zip') . '.php';
        }
        if ($entry === null) {
            foreach ((array)glob($tmp . '/*/plugin.php') as $f) { $entry = $f; break; }
        }
        if ($entry === null) {
            foreach ((array)glob($tmp . '/*.php') as $f) { $entry = $f; break; }
        }
        if ($entry === null) {
            self::removeDir($tmp);
            return ['ok' => false, 'error' => '插件包中未找到 plugin.php'];
        }
        try {
            if ($type === 'addon') {
                $def = require $entry;
                if (!is_array($def)) throw new \RuntimeException('addon 插件必须返回数组');
                $info = $def['info'] ?? $def;
            } else {
                $obj = require $entry;
                if (!is_object($obj) || !method_exists($obj, 'info')) throw new \RuntimeException('插件文件必须返回带 info() 的对象');
                $info = $obj->info();
            }
            $id = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($info['id'] ?? ''));
            if ($id === '') $id = preg_replace('/[^a-zA-Z0-9_\-]/', '', basename($zipFile, '.zip'));
            if ($id === '' || $id === '.' || $id === '..') {
                $folder = basename(dirname($entry));
                $id = preg_replace('/[^a-zA-Z0-9_\-]/', '', $folder);
            }
            if ($id === '' || $id === '.' || $id === '..') throw new \RuntimeException('无法识别插件 ID');
            $info['id'] = $id;
            $info['type'] = $type;

            $root = dirname($entry);
            $target = PLUGIN_PATH . '/' . $type . '/' . $id;
            if (is_file(PLUGIN_PATH . '/' . $type . '/' . $id . '.php')) {
                @unlink(PLUGIN_PATH . '/' . $type . '/' . $id . '.php');
            }
            if (is_dir($target)) self::removeDir($target);
            if (!@mkdir($target, 0755, true)) throw new \RuntimeException('无法创建插件目录');
            self::copyDir($root, $target);
            if (!is_file($target . '/plugin.php')) {
                @copy($entry, $target . '/plugin.php');
            }
            // 如果是 zip 根目录为插件目录，把 entry 所在目录当成根；清理临时目录
            self::removeDir($tmp);
            self::discover($type, true);
            return ['ok' => true, 'type' => $type, 'id' => $id, 'title' => (string)($info['title'] ?? $id), 'path' => $target];
        } catch (\Throwable $e) {
            self::removeDir($tmp);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /* ------------------------------------------------------------------
     * 日志 / 工具
     * ------------------------------------------------------------------ */
    public static function logError(string $message, \Throwable $e): void
    {
        $text = $message . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
        log_write('plugin', $text);
        try {
            Db::table('plugin_log')->insert([
                'plugin' => '', 'event' => $message, 'data' => mb_substr($text, 0, 4000), 'created_at' => now(),
            ]);
        } catch (\Throwable $ignore) {}
    }

    public static function log(string $plugin, string $event, $data = null): void
    {
        try {
            Db::table('plugin_log')->insert([
                'plugin' => $plugin, 'event' => $event,
                'data' => is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => now(),
            ]);
        } catch (\Throwable $ignore) {}
    }

    protected static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) return;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            if ($f->isDir()) @rmdir($f->getPathname());
            else @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    protected static function copyDir(string $src, string $dst): void
    {
        if (!is_dir($dst)) @mkdir($dst, 0755, true);
        foreach ((array)glob($src . '/*') as $path) {
            $name = basename($path);
            if ($name === '.' || $name === '..') continue;
            if (is_dir($path)) self::copyDir($path, $dst . '/' . $name);
            else @copy($path, $dst . '/' . $name);
        }
    }
}
