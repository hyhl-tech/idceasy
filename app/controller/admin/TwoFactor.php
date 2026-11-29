<?php
/**
 * 后台两步验证：登录验证 + 开关设置
 */
namespace app\controller\admin;

use think\Controller;
use think\Db;
use think\Response;
use think\Session;

class TwoFactor extends Controller
{
    protected string $theme = 'admin';

    public function index(): Response
    {
        if (current_admin()) return Response::redirect(admin_url('/'));
        $aid = (int)Session::get('2fa_aid', 0);
        $at = (int)Session::get('2fa_at', 0);
        if (!$aid || time() - $at > 600) {
            Session::forget('2fa_aid');
            return Response::redirect(admin_url('/login'));
        }
        $admin = Db::table('admin')->where('id', $aid)->find();
        if (!$admin || (int)$admin['status'] !== 1) return Response::redirect(admin_url('/login'));
        $error = '';
        if ($this->request->isPost()) {
            $tries = (int)Session::get('2fa_tries', 0);
            if ($tries >= 5) {
                $error = '验证次数过多，请重新登录';
            } elseif (!\app\service\Totp::verify((string)$admin['totp_secret'], (string)$this->request->param('code'))) {
                Session::set('2fa_tries', $tries + 1);
                $error = '动态验证码不正确';
            } else {
                Session::forget('2fa_tries');
                Session::forget('2fa_aid');
                Session::forget('2fa_at');
                Session::set('aid', (int)$admin['id']);
                Db::table('admin')->where('id', $admin['id'])->update([
                    'last_login_at' => now(), 'last_login_ip' => client_ip(),
                ]);
                Db::table('admin_log')->insert([
                    'admin_id' => (int)$admin['id'], 'action' => '登录后台（两步验证）', 'detail' => '',
                    'ip' => client_ip(), 'created_at' => now(),
                ]);
                hook('admin.login', ['admin_id' => (int)$admin['id'], '2fa' => true]);
                return Response::redirect(admin_url('/'));
            }
        }
        return $this->view('2fa', ['admin' => $admin, 'error' => $error]);
    }

    public function setup(): Response
    {
        $admin = current_admin();
        if (!$admin) return Response::redirect(admin_url('/login'));
        $enabled = (int)($admin['totp_enabled'] ?? 0) === 1;
        $error = '';
        if ($this->request->isPost()) {
            if ($this->request->param('action') === 'disable') {
                if (!password_verify((string)$this->request->param('password'), $admin['password'])) {
                    $error = '当前密码错误';
                } else {
                    Db::table('admin')->where('id', $admin['id'])->update(['totp_enabled' => 0, 'totp_secret' => '']);
                    return $this->success('两步验证已关闭', admin_url('/settings?tab=account'));
                }
            } else {
                $secret = (string)Session::get('admin_totp_secret', '');
                if ($secret === '') {
                    $error = '密钥已过期，请刷新页面';
                } elseif (!\app\service\Totp::verify($secret, (string)$this->request->param('code'))) {
                    $error = '验证码不正确，请确认手机时间准确';
                } else {
                    Db::table('admin')->where('id', $admin['id'])->update(['totp_secret' => $secret, 'totp_enabled' => 1]);
                    Session::forget('admin_totp_secret');
                    return $this->success('两步验证已开启', admin_url('/settings?tab=account'));
                }
            }
        }
        $secret = '';
        $uri = '';
        if (!$enabled) {
            $secret = (string)Session::get('admin_totp_secret', '');
            if ($secret === '') {
                $secret = \app\service\Totp::secret();
                Session::set('admin_totp_secret', $secret);
            }
            $uri = \app\service\Totp::uri($secret, $admin['email'] ?: $admin['username'], cfg('site_name', 'idceasy') . ' Admin');
        }
        return $this->view('2fa_setup', compact('admin', 'enabled', 'secret', 'uri', 'error'));
    }
}
