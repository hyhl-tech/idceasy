<?php
/**
 * 后台：系统设置
 */
namespace app\controller\admin;

use app\service\Mailer;
use think\Db;
use think\Plugin;
use think\Response;

class Setting extends Base
{
    protected string $perm = 'setting';

    public function index(): Response
    {
        $tab = (string)$this->request->param('tab', 'general');
        $tabs = $this->tabs();
        if (!isset($tabs[$tab])) $tab = 'general';

        if ($this->request->isPost()) {
            $action = (string)$this->request->param('action', 'save');
            if ($action === 'test_mail') {
                $to = (string)$this->request->param('to', current_admin()['email'] ?? '');
                if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return $this->error('请填写有效的收件邮箱');
                $res = Mailer::test($to);
                return !empty($res['ok']) ? $this->success($res['msg']) : $this->error($res['msg']);
            }
            if ($action === 'regen_cron') {
                cfg_set('cron_token', random_str(32));
                $this->logAction('重置定时任务令牌');
                return $this->success('令牌已重置', admin_url('/settings?tab=api'));
            }
            if ($action === 'admin_password') {
                $admin = current_admin();
                if (!password_verify((string)$this->request->param('old_password'), $admin['password'])) {
                    return $this->error('当前密码错误');
                }
                $new = (string)$this->request->param('new_password');
                if (strlen($new) < password_min_length()) return $this->error('新密码至少 ' . password_min_length() . ' 位');
                if ($new !== (string)$this->request->param('new_password2')) return $this->error('两次密码不一致');
                Db::table('admin')->where('id', $admin['id'])->update(['password' => password_hash($new, PASSWORD_DEFAULT)]);
                $this->logAction('修改管理员密码');
                return $this->success('密码已修改');
            }
            foreach ($tabs[$tab]['fields'] as $field) {
                if (!empty($field['readonly'])) continue;
                $name = $field['name'];
                if (($field['type'] ?? '') === 'password') {
                    $v = (string)$this->request->param($name);
                    if ($v !== '') cfg_set($name, $v);
                    continue;
                }
                if (($field['type'] ?? '') === 'checkbox') {
                    cfg_set($name, $this->request->bool($name) ? '1' : '0');
                    continue;
                }
                cfg_set($name, (string)$this->request->param($name, ''));
            }
            $this->logAction('保存设置', ['tab' => $tab]);
            return $this->success('设置已保存', admin_url('/settings?tab=' . $tab));
        }

        $values = cfg();
        $admin = current_admin();
        $cronUrl = abs_url('/cron.php?token=' . cfg('cron_token', ''));
        return $this->view('setting', [
            'tabs' => $tabs, 'tab' => $tab, 'values' => $values, 'admin' => $admin, 'cronUrl' => $cronUrl,
            'fields' => $tabs[$tab]['fields'], 'tabTitle' => $tabs[$tab]['title'],
        ]);
    }

    protected function tabs(): array
    {
        $themes = [];
        foreach ((array)glob(BASE_PATH . '/template/*', GLOB_ONLYDIR) as $dir) $themes[basename($dir)] = basename($dir);
        $registrars = [];
        foreach (Plugin::discover('registrar') as $id => $info) $registrars[$id] = $info['title'] ?? $id;
        $currencies = array_column(Db::table('currency')->select(), 'code', 'code');

        return [
            'general' => ['title' => '站点设置', 'icon' => 'settings', 'fields' => [
                ['name' => 'site_name', 'label' => '站点名称', 'type' => 'text'],
                ['name' => 'site_url', 'label' => '站点地址', 'type' => 'text', 'help' => '如 https://idceasy.site，用于邮件链接与回调'],
                ['name' => 'site_slogan', 'label' => '站点标语', 'type' => 'text'],
                ['name' => 'site_logo', 'label' => 'Logo 图片地址', 'type' => 'text', 'help' => '留空使用文字 Logo'],
                ['name' => 'company_name', 'label' => '公司名称', 'type' => 'text'],
                ['name' => 'company_email', 'label' => '联系邮箱', 'type' => 'text'],
                ['name' => 'company_phone', 'label' => '联系电话', 'type' => 'text'],
                ['name' => 'company_address', 'label' => '公司地址', 'type' => 'text'],
                ['name' => 'icp', 'label' => 'ICP 备案号', 'type' => 'text'],
                ['name' => 'footer_html', 'label' => '页脚附加 HTML', 'type' => 'textarea'],
                ['name' => 'front_notice', 'label' => '前台通知条', 'type' => 'textarea', 'help' => '显示在页面顶部，支持 HTML'],
                ['name' => 'currency', 'label' => '默认货币', 'type' => 'select', 'options' => $currencies],
                ['name' => 'theme', 'label' => '前台主题', 'type' => 'select', 'options' => $themes],
                ['name' => 'announce_home_count', 'label' => '首页公告数量', 'type' => 'number'],
                ['name' => 'signup_enabled', 'label' => '允许注册', 'type' => 'checkbox'],
                ['name' => 'require_email_verify', 'label' => '注册需验证邮箱', 'type' => 'checkbox'],
                ['name' => 'maintenance', 'label' => '维护模式', 'type' => 'checkbox', 'help' => '开启后前台显示维护提示'],
                ['name' => 'custom_css', 'label' => '自定义 CSS', 'type' => 'code', 'rows' => 8, 'help' => '追加到前台所有页面'],
                ['name' => 'custom_js', 'label' => '自定义 JS', 'type' => 'code', 'rows' => 8, 'help' => '追加到前台所有页面底部'],
            ]],
            'mail' => ['title' => '邮件设置', 'icon' => 'mail', 'fields' => [
                ['name' => 'mail_driver', 'label' => '发送方式', 'type' => 'select',
                    'options' => ['smtp' => '原生 SMTP', 'mail' => 'PHP mail()', 'log' => '仅写日志（调试）']],
                ['name' => 'mail_queue', 'label' => '使用队列异步发送', 'type' => 'checkbox'],
                ['name' => 'smtp_host', 'label' => 'SMTP 服务器', 'type' => 'text'],
                ['name' => 'smtp_port', 'label' => 'SMTP 端口', 'type' => 'number', 'help' => 'SSL 常用 465，STARTTLS 常用 587'],
                ['name' => 'smtp_user', 'label' => 'SMTP 用户名', 'type' => 'text'],
                ['name' => 'smtp_pass', 'label' => 'SMTP 密码', 'type' => 'password', 'help' => '留空表示不修改'],
                ['name' => 'smtp_secure', 'label' => '加密方式', 'type' => 'select', 'options' => ['ssl' => 'SSL', 'tls' => 'STARTTLS', 'none' => '不加密']],
                ['name' => 'smtp_from', 'label' => '发件邮箱', 'type' => 'text'],
                ['name' => 'smtp_from_name', 'label' => '发件人名称', 'type' => 'text'],
            ]],
            'billing' => ['title' => '计费设置', 'icon' => 'file', 'fields' => [
                ['name' => 'invoice_prefix', 'label' => '账单编号前缀', 'type' => 'text'],
                ['name' => 'order_prefix', 'label' => '订单编号前缀', 'type' => 'text'],
                ['name' => 'invoice_due_days', 'label' => '账单有效期（天）', 'type' => 'number'],
                ['name' => 'renewal_days', 'label' => '提前生成续费账单（天）', 'type' => 'number'],
                ['name' => 'suspend_days', 'label' => '逾期暂停（天）', 'type' => 'number'],
                ['name' => 'terminate_days', 'label' => '逾期终止（天）', 'type' => 'number'],
                ['name' => 'tax_enabled', 'label' => '启用税费', 'type' => 'checkbox'],
                ['name' => 'affiliate_enabled', 'label' => '启用联盟推广', 'type' => 'checkbox'],
                ['name' => 'affiliate_rate', 'label' => '默认佣金比例（%）', 'type' => 'number'],
                ['name' => 'ticket_auto_close_days', 'label' => '工单自动关闭（天）', 'type' => 'number'],
            ]],
            'domain' => ['title' => '域名设置', 'icon' => 'globe', 'fields' => [
                ['name' => 'domain_default_registrar', 'label' => '默认注册商', 'type' => 'select', 'options' => $registrars,
                    'help' => 'TLD 未单独绑定注册商时使用。'],
                ['name' => 'domain_compare', 'label' => '启用多上游比价', 'type' => 'checkbox',
                    'help' => '开启后，查询会同时询问已启用的注册商，按成本价 + 加价生成售价，并自动选择最低成本下单。最多比较 3 家，避免查询过慢。'],
                ['name' => 'domain_markup', 'label' => '比价加价（%）', 'type' => 'number',
                    'help' => '仅在比价开启且上游返回价格时生效。填 15 表示按成本加价 15%。'],
            ]],
            'api' => ['title' => '接口与自动化', 'icon' => 'plug', 'fields' => [
                ['name' => 'api_whmcs_enabled', 'label' => '启用 WHMCS 兼容 API', 'type' => 'checkbox'],
                ['name' => 'api_whmcs_identifier', 'label' => 'WHMCS API 标识', 'type' => 'text'],
                ['name' => 'api_whmcs_secret', 'label' => 'WHMCS API 密钥', 'type' => 'password'],
                ['name' => 'api_cube_enabled', 'label' => '启用魔方财务桥接 API', 'type' => 'checkbox'],
                ['name' => 'api_cube_key', 'label' => '魔方桥接密钥', 'type' => 'password'],
                ['name' => 'cron_token', 'label' => '定时任务令牌', 'type' => 'text', 'readonly' => true],
                ['name' => 'api_rate_limit', 'label' => 'API 每分钟请求上限', 'type' => 'number', 'help' => '0 表示不限制'],
            ]],
            'notification' => ['title' => '通知设置', 'icon' => 'bell', 'fields' => [
                ['name' => 'notify_events', 'label' => '需要投递的事件', 'type' => 'text', 'help' => '逗号分隔，留空表示全部；如 order.paid,ticket.created,host.provisioned'],
                ['name' => 'notify_admin_email', 'label' => '管理员通知邮箱', 'type' => 'text', 'help' => '可选，用于邮件兜底通知'],
                ['name' => 'ticket_attachment_enabled', 'label' => '允许工单附件', 'type' => 'checkbox'],
                ['name' => 'ticket_attachment_size', 'label' => '附件大小上限（MB）', 'type' => 'number'],
            ]],
            'security' => ['title' => '安全设置', 'icon' => 'shield', 'fields' => [
                ['name' => 'password_min_length', 'label' => '密码最小长度', 'type' => 'number'],
                ['name' => 'admin_login_notify', 'label' => '管理员异地登录提醒', 'type' => 'checkbox', 'help' => '需配置通知渠道或邮件'],
                ['name' => 'force_https', 'label' => '强制 HTTPS', 'type' => 'checkbox', 'help' => '开启后 HTTP 请求会跳转到 HTTPS，请确保证书已配置'],
            ]],
            'supplier' => ['title' => '货源设置', 'icon' => 'cloud', 'fields' => [
                ['name' => 'supplier_default_markup', 'label' => '默认加价（%）', 'type' => 'number', 'help' => '新建货源时的默认值'],
                ['name' => 'supplier_auto_price', 'label' => '默认自动定价', 'type' => 'checkbox', 'help' => '同步上游产品时自动覆盖售价'],
            ]],
            'account' => ['title' => '管理员账户', 'icon' => 'shield', 'fields' => []],
        ];
    }

    /** 自定义配置项：key 以 custom_ 开头，模板中用 {cfg('custom_xxx')} 读取 */
    public function custom(): Response
    {
        if (!can('setting.custom')) throw new \think\HttpException('无权管理自定义配置', 403);
        if ($this->request->isPost()) {
            $action = (string)$this->request->param('action', 'save');
            if ($action === 'delete') {
                $key = (string)$this->request->param('key');
                if (preg_match('/^custom_[a-zA-Z0-9_\-]+$/', $key)) {
                    Db::table('config')->where('k', $key)->delete();
                    Db::table('config')->where('k', 'desc_' . $key)->delete();
                    $this->logAction('删除自定义配置', ['key' => $key]);
                }
                return $this->success('已删除', admin_url('/settings/custom'));
            }
            $key = trim((string)$this->request->param('key'));
            if (!preg_match('/^custom_[a-zA-Z0-9_\-]{1,50}$/', $key)) {
                return $this->error('配置键必须以 custom_ 开头，只能包含字母、数字、下划线和短横线');
            }
            cfg_set($key, (string)$this->request->param('value'));
            cfg_set('desc_' . $key, (string)$this->request->param('description'));
            $this->logAction('保存自定义配置', ['key' => $key]);
            return $this->success('已保存', admin_url('/settings/custom'));
        }
        $rows = Db::table('config')->whereRaw("`k` LIKE 'custom\\_%'", [])->order('k')->select();
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'key' => $row['k'], 'value' => $row['v'],
                'description' => (string)cfg('desc_' . $row['k'], ''),
            ];
        }
        return $this->view('setting_custom', ['items' => $items, 'title' => '自定义配置']);
    }
}
