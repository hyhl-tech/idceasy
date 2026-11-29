<?php
/**
 * 开放 API v1（用户级 API Key）
 * 认证：Authorization: Bearer ice_xxx  或 ?api_key=ice_xxx
 */
namespace app\controller\api;

use app\service\Billing;
use app\service\Provision;
use think\Controller;
use think\Db;
use think\Response;

class V1 extends Controller
{
    protected string $theme = 'default';
    protected ?array $user = null;

    public function index(string $action): Response
    {
        $key = '';
        $auth = $this->request->header('Authorization');
        if (stripos($auth, 'Bearer ') === 0) $key = trim(substr($auth, 7));
        if ($key === '') $key = (string)$this->request->param('api_key', '');
        if ($key === '') return $this->fail('缺少 API 密钥', 401);
        $this->user = Db::table('user')->where('api_key', $key)->where('status', 1)->find();
        if (!$this->user) return $this->fail('API 密钥无效', 401);

        Db::table('api_log')->insert([
            'user_id' => (int)$this->user['id'], 'key_name' => 'v1', 'method' => $this->request->method(),
            'path' => 'api/v1/' . $action, 'ip' => client_ip(), 'created_at' => now(),
        ]);
        try {
            return $this->dispatch($action);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage(), 422);
        }
    }

    protected function dispatch(string $action): Response
    {
        $uid = (int)$this->user['id'];
        switch ($action) {
            case 'ping':
                return $this->ok(['version' => \think\App::version(), 'time' => now()]);
            case 'profile':
                return $this->ok([
                    'id' => $uid, 'email' => $this->user['email'], 'name' => $this->user['name'],
                    'balance' => (float)$this->user['balance'], 'currency' => $this->user['currency'],
                ]);
            case 'products':
                $out = [];
                foreach (Db::table('product')->where(['status' => 1, 'hidden' => 0])->order('sort')->select() as $p) {
                    $pricing = [];
                    foreach (Db::table('pricing')->where('product_id', $p['id'])->where('enabled', 1)->select() as $pr) {
                        $pricing[$pr['cycle']] = ['price' => (float)$pr['price'], 'setup_fee' => (float)$pr['setup_fee'], 'currency' => $pr['currency']];
                    }
                    $options = [];
                    foreach (Db::table('product_option')->where('product_id', $p['id'])->order('sort')->select() as $opt) {
                        $values = [];
                        foreach (Db::table('product_option_value')->where('option_id', $opt['id'])->order('sort')->select() as $v) {
                            $values[] = ['id' => (int)$v['id'], 'name' => $v['name'], 'price' => (float)$v['price']];
                        }
                        $options[] = ['id' => (int)$opt['id'], 'name' => $opt['name'], 'type' => $opt['type'], 'required' => (int)$opt['required'], 'values' => $values];
                    }
                    $out[] = ['id' => (int)$p['id'], 'name' => $p['name'], 'type' => $p['type'],
                        'slug' => $p['slug'], 'group_id' => (int)$p['group_id'],
                        'description' => strip_tags((string)$p['description']), 'pricing' => $pricing, 'options' => $options];
                }
                return $this->ok($out);
            case 'services':
                $rows = Db::table('host')->where('user_id', $uid)->order('id', 'desc')->select();
                return $this->ok(array_map(fn($h) => [
                    'id' => (int)$h['id'], 'domain' => $h['domain'], 'status' => $h['status'],
                    'product_id' => (int)$h['product_id'], 'next_due' => $h['next_due'],
                    'ip' => $h['ip'], 'auto_renew' => (int)($h['auto_renew'] ?? 1),
                ], $rows));
            case 'service':
                $h = Db::table('host')->where(['id' => $this->request->int('id'), 'user_id' => $uid])->find();
                if (!$h) return $this->fail('服务不存在', 404);
                return $this->ok(['id' => (int)$h['id'], 'domain' => $h['domain'], 'username' => $h['username'],
                    'status' => $h['status'], 'ip' => $h['ip'], 'next_due' => $h['next_due'],
                    'product_id' => (int)$h['product_id'], 'cycle' => $h['cycle'],
                    'usage' => in_array($h['status'], ['active', 'suspended'], true) ? Provision::usage((int)$h['id']) : null]);
            case 'service.action':
                if (!$this->request->isPost()) return $this->fail('请使用 POST', 405);
                $id = $this->request->int('id');
                $h = Db::table('host')->where(['id' => $id, 'user_id' => $uid])->find();
                if (!$h) return $this->fail('服务不存在', 404);
                $action = (string)$this->request->param('action');
                $res = match ($action) {
                    'renew' => Billing::createServiceRenewal('host', $id, max(1, $this->request->int('years', 1))),
                    'cancel' => (function () use ($id, $h, $uid) {
                        Db::table('host')->where('id', $id)->update(['cancel_at' => $h['next_due'], 'auto_renew' => 0, 'cancel_reason' => 'API 取消', 'updated_at' => now()]);
                        return ['ok' => true, 'cancel_at' => $h['next_due']];
                    })(),
                    'password' => Provision::changePassword($id, (string)$this->request->param('password')),
                    'login' => Provision::loginUrl($id),
                    'usage' => Provision::usage($id),
                    default => ['ok' => false, 'error' => '未知操作'],
                };
                return !empty($res['ok']) ? $this->ok($res) : $this->fail((string)($res['error'] ?? '操作失败'));
            case 'order.get':
                $o = Db::table('order')->where(['id' => $this->request->int('id'), 'user_id' => $uid])->find();
                if (!$o) return $this->fail('订单不存在', 404);
                $o['items'] = Db::table('order_item')->where('order_id', $o['id'])->select();
                $o['invoice'] = Db::table('invoice')->where('order_id', $o['id'])->find();
                return $this->ok($o);
            case 'orders':
                $rows = Db::table('order')->where('user_id', $uid)->order('id', 'desc')->limit(100)->select();
                return $this->ok($rows);
            case 'domains':
                $rows = Db::table('domain')->where('user_id', $uid)->order('id', 'desc')->select();
                return $this->ok(array_map(fn($d) => [
                    'id' => (int)$d['id'], 'domain' => $d['domain'], 'status' => $d['status'],
                    'expire_date' => $d['expire_date'], 'auto_renew' => (int)$d['auto_renew'],
                    'registrar' => $d['registrar'],
                ], $rows));
            case 'domain.action':
                if (!$this->request->isPost()) return $this->fail('请使用 POST', 405);
                $id = $this->request->int('id');
                $d = Db::table('domain')->where(['id' => $id, 'user_id' => $uid])->find();
                if (!$d) return $this->fail('域名不存在', 404);
                $res = match ((string)$this->request->param('action')) {
                    'renew' => Billing::createServiceRenewal('domain', $id, max(1, $this->request->int('years', 1))),
                    'sync' => \app\service\DomainService::sync($id),
                    'ns' => \app\service\DomainService::setNs($id, (array)$this->request->param('ns', [])),
                    'lock' => \app\service\DomainService::setLock($id, $this->request->bool('enable')),
                    'privacy' => \app\service\DomainService::setPrivacy($id, $this->request->bool('enable')),
                    'epp' => \app\service\DomainService::getEpp($id),
                    default => ['ok' => false, 'error' => '未知操作'],
                };
                return !empty($res['ok']) ? $this->ok($res) : $this->fail((string)($res['error'] ?? '操作失败'));
            case 'invoices':
                $rows = Db::table('invoice')->where('user_id', $uid)->order('id', 'desc')->limit(100)->select();
                return $this->ok(array_map(fn($i) => [
                    'id' => (int)$i['id'], 'invoice_no' => $i['invoice_no'], 'total' => (float)$i['total'],
                    'paid' => (float)$i['paid'], 'balance' => round((float)$i['total'] - (float)$i['paid'], 2),
                    'status' => $i['status'], 'due_at' => $i['due_at'], 'currency' => $i['currency'],
                ], $rows));
            case 'invoice':
                $i = Db::table('invoice')->where(['id' => $this->request->int('id'), 'user_id' => $uid])->find();
                if (!$i) return $this->fail('账单不存在', 404);
                return $this->ok(['id' => (int)$i['id'], 'invoice_no' => $i['invoice_no'],
                    'total' => (float)$i['total'], 'paid' => (float)$i['paid'], 'status' => $i['status'],
                    'items' => Db::table('invoice_item')->where('invoice_id', $i['id'])->select(),
                    'transactions' => Db::table('transaction')->where('invoice_id', $i['id'])->select()]);
            case 'order.create':
                if (!$this->request->isPost()) return $this->fail('请使用 POST', 405);
                $items = $this->request->json()['items'] ?? $this->request->param('items', []);
                if (!is_array($items) || !$items) return $this->fail('缺少 items');
                return $this->ok(Billing::createOrder($uid, $items, ['note' => 'API v1', 'coupon' => (string)$this->request->param('coupon', '')]));
            case 'invoice.pay':
                if (!$this->request->isPost()) return $this->fail('请使用 POST', 405);
                $res = Billing::payWithBalance($this->request->int('id'), $uid);
                return !empty($res['ok']) ? $this->ok($res) : $this->fail($res['error'] ?? '支付失败');
            case 'topup':
                if (!$this->request->isPost()) return $this->fail('请使用 POST', 405);
                $res = Billing::createTopup($uid, (float)$this->request->param('amount', 0));
                return $this->ok($res);
            case 'transactions':
                return $this->ok(Db::table('transaction')->where('user_id', $uid)->order('id', 'desc')->limit(100)->select());
            case 'tickets':
                $rows = Db::table('ticket')->where('user_id', $uid)->order('id', 'desc')->limit(50)->select();
                return $this->ok(array_map(fn($t) => [
                    'id' => (int)$t['id'], 'subject' => $t['subject'], 'status' => $t['status'],
                    'priority' => $t['priority'], 'last_reply_at' => $t['last_reply_at'],
                ], $rows));
            case 'ticket':
                $t = Db::table('ticket')->where(['id' => $this->request->int('id'), 'user_id' => $uid])->find();
                if (!$t) return $this->fail('工单不存在', 404);
                return $this->ok($t + ['replies' => Db::table('ticket_reply')->where('ticket_id', $t['id'])->where('is_internal', 0)->order('id')->select()]);
            case 'ticket.create':
                if (!$this->request->isPost()) return $this->fail('请使用 POST', 405);
                $subject = trim((string)$this->request->param('subject'));
                $message = trim((string)$this->request->param('message'));
                if (!$subject || !$message) return $this->fail('主题与内容不能为空');
                $id = Db::table('ticket')->insert([
                    'user_id' => $uid, 'dept_id' => $this->request->int('dept_id', 1), 'subject' => $subject,
                    'status' => 'open', 'priority' => 'normal', 'last_reply_at' => now(), 'created_at' => now(),
                ]);
                Db::table('ticket_reply')->insert([
                    'ticket_id' => $id, 'user_id' => $uid, 'admin_id' => 0, 'message' => $message, 'created_at' => now(),
                ]);
                hook('ticket.created', ['ticket_id' => $id, 'user_id' => $uid]);
                return $this->ok(['ticket_id' => $id]);
            case 'ticket.reply':
                if (!$this->request->isPost()) return $this->fail('请使用 POST', 405);
                $id = $this->request->int('id');
                $t = Db::table('ticket')->where(['id' => $id, 'user_id' => $uid])->find();
                if (!$t) return $this->fail('工单不存在', 404);
                if ($t['status'] === 'closed') return $this->fail('工单已关闭');
                $message = trim((string)$this->request->param('message'));
                if ($message === '') return $this->fail('回复内容不能为空');
                Db::table('ticket_reply')->insert(['ticket_id' => $id, 'user_id' => $uid, 'admin_id' => 0, 'message' => $message, 'created_at' => now()]);
                Db::table('ticket')->where('id', $id)->update(['status' => 'customer_reply', 'last_reply_at' => now()]);
                hook('ticket.replied', ['ticket_id' => $id]);
                return $this->ok(['ticket_id' => $id]);
            case 'affiliate':
                $aff = Db::table('affiliate')->where('user_id', $uid)->find();
                return $this->ok($aff ?: ['code' => $this->user['affiliate_code'], 'rate' => (float)cfg('affiliate_rate', 10)]);
            default:
                return $this->fail('未知接口: ' . $action, 404);
        }
    }

    protected function ok($data): Response
    {
        return Response::json(['ok' => true, 'data' => $data]);
    }

    protected function fail(string $msg, int $code = 400): Response
    {
        return Response::json(['ok' => false, 'error' => $msg], $code);
    }
}
