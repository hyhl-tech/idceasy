<?php
/**
 * 魔方财务桥接 API（idceasy Bridge v1）
 * 用于魔方财务 / 自研系统与 idceasy 双向同步客户、订单、账单、服务、域名。
 * 认证：请求头 X-ICE-KEY 或参数 key；可选 HMAC 签名 sign=HMAC_SHA256(timestamp.body, key)
 */
namespace app\controller\api;

use app\service\Billing;
use app\service\DomainService;
use app\service\Provision;
use think\Controller;
use think\Db;
use think\Response;

class Cube extends Controller
{
    protected string $theme = 'default';

    public function index(): Response
    {
        if ((string)cfg('api_cube_enabled', '0') !== '1') return $this->fail('魔方桥接未启用', 403);
        $key = (string)($this->request->header('X-ICE-KEY') ?: $this->request->param('key'));
        $expected = (string)cfg('api_cube_key', '');
        if ($expected === '' || !hash_equals($expected, $key)) return $this->fail('认证失败', 401);

        $raw = $this->request->raw();
        $timestamp = (string)$this->request->header('X-ICE-TIMESTAMP');
        $sign = (string)$this->request->header('X-ICE-SIGN');
        if ($sign !== '') {
            if (abs(time() - (int)$timestamp) > 300) return $this->fail('签名已过期', 401);
            if (!hash_equals(hash_hmac('sha256', $timestamp . $raw, $expected), $sign)) {
                return $this->fail('签名错误', 401);
            }
        }

        $payload = $this->request->json();
        $action = (string)($payload['action'] ?? $this->request->param('action', 'ping'));
        $data = $payload['data'] ?? $payload;
        Db::table('api_log')->insert([
            'user_id' => 0, 'key_name' => 'cube', 'method' => $this->request->method(),
            'path' => 'api/cube/' . $action, 'ip' => client_ip(), 'created_at' => now(),
        ]);
        try {
            $result = $this->dispatch($action, is_array($data) ? $data : []);
        } catch (\Throwable $e) {
            log_write('api', 'Cube ' . $action . ': ' . $e->getMessage());
            return $this->fail($e->getMessage(), 500);
        }
        return $this->ok($result);
    }

    protected function dispatch(string $action, array $d)
    {
        [$limit, $offset] = $this->page($d);
        switch ($action) {
            case 'ping':
                return ['version' => \think\App::version(), 'time' => now(), 'protocol' => 'bridge-v1'];
            case 'stats':
                return [
                    'clients' => Db::table('user')->count(), 'orders' => Db::table('order')->count(),
                    'hosts' => Db::table('host')->whereIn('status', ['active', 'suspended'])->count(),
                    'domains' => Db::table('domain')->count(), 'unpaid' => Db::table('invoice')->where('status', 'unpaid')->count(),
                    'products' => Db::table('product')->where('status', 1)->count(),
                    'revenue_month' => (float)Db::table('transaction')->where('status', 'success')
                        ->where('invoice_id', '>', 0)->whereRaw('created_at >= ?', [date('Y-m-01 00:00:00')])->sum('amount'),
                ];
            case 'client.list':
                $q = Db::table('user')->order('id', 'desc')->limit($limit, $offset);
                if (!empty($d['keyword'])) $q->whereRaw('(email LIKE ? OR name LIKE ? OR company LIKE ?)',
                    ['%' . $d['keyword'] . '%', '%' . $d['keyword'] . '%', '%' . $d['keyword'] . '%']);
                if (isset($d['status']) && $d['status'] !== '') $q->where('status', (int)$d['status']);
                return array_map(fn($u) => $this->client($u), $q->select());
            case 'client.get':
                $u = Db::table('user')->where('id', (int)($d['id'] ?? 0))->find()
                    ?: Db::table('user')->where('email', (string)($d['email'] ?? ''))->find();
                return $u ? $this->client($u) : ['error' => '客户不存在'];
            case 'client.create':
                return $this->clientCreate($d);
            case 'client.update':
                return $this->clientUpdate($d);
            case 'client.delete':
                $id = (int)($d['id'] ?? 0);
                if (!Db::table('user')->where('id', $id)->exists()) return ['error' => '客户不存在'];
                if (Db::table('host')->where('user_id', $id)->exists() || Db::table('invoice')->where('user_id', $id)->exists()) {
                    Db::table('user')->where('id', $id)->update(['status' => 0, 'updated_at' => now()]);
                    return ['id' => $id, 'disabled' => true, 'msg' => '客户有业务记录，已禁用'];
                }
                Db::table('user')->where('id', $id)->delete();
                return ['id' => $id, 'deleted' => true];
            case 'product.list':
                $q = Db::table('product')->where('status', 1)->order('sort')->limit($limit, $offset);
                if (!empty($d['group_id'])) $q->where('group_id', (int)$d['group_id']);
                $out = [];
                foreach ($q->select() as $p) {
                    $pricing = [];
                    $options = [];
                    foreach (Db::table('pricing')->where('product_id', $p['id'])->where('enabled', 1)->select() as $pr) {
                        $pricing[$pr['cycle']] = [
                            'price' => (float)$pr['price'], 'setup_fee' => (float)$pr['setup_fee'],
                            'currency' => $pr['currency'] ?: base_currency(),
                        ];
                    }
                    foreach (Db::table('product_option')->where('product_id', $p['id'])->order('sort')->select() as $opt) {
                        $values = [];
                        foreach (Db::table('product_option_value')->where('option_id', $opt['id'])->order('sort')->select() as $v) {
                            $values[] = ['id' => (int)$v['id'], 'name' => $v['name'], 'price' => (float)$v['price']];
                        }
                        $options[] = ['id' => (int)$opt['id'], 'name' => $opt['name'], 'type' => $opt['type'],
                            'required' => (int)$opt['required'], 'values' => $values];
                    }
                    $out[] = ['id' => (int)$p['id'], 'name' => $p['name'], 'type' => $p['type'],
                        'description' => strip_tags((string)$p['description']),
                        'group_id' => (int)$p['group_id'],
                        'group_name' => (string)Db::table('product_group')->where('id', $p['group_id'])->value('name', ''),
                        'module' => $p['module'], 'stock' => (int)$p['stock'],
                        'pricing' => $pricing, 'options' => $options];
                }
                return $out;
            case 'product.get':
                $pid = (int)($d['id'] ?? 0);
                $p = Db::table('product')->where('id', $pid)->find();
                if (!$p) return ['error' => '产品不存在'];
                $pricing = [];
                foreach (Db::table('pricing')->where('product_id', $pid)->where('enabled', 1)->select() as $pr) {
                    $pricing[$pr['cycle']] = ['price' => (float)$pr['price'], 'setup_fee' => (float)$pr['setup_fee'], 'currency' => $pr['currency']];
                }
                return ['id' => (int)$p['id'], 'name' => $p['name'], 'type' => $p['type'], 'description' => $p['description'],
                    'module' => $p['module'], 'stock' => (int)$p['stock'], 'pricing' => $pricing];
            case 'product.groups':
                return array_map(fn($g) => ['id' => (int)$g['id'], 'name' => $g['name'], 'slug' => $g['slug']], Db::table('product_group')->order('sort')->select());
            case 'order.list':
                $q = Db::table('order')->order('id', 'desc')->limit($limit, $offset);
                if (!empty($d['user_id'])) $q->where('user_id', (int)$d['user_id']);
                if (!empty($d['status'])) $q->where('status', (string)$d['status']);
                return array_map(fn($o) => $this->order($o), $q->select());
            case 'order.get':
                $o = Db::table('order')->where('id', (int)($d['id'] ?? 0))->find();
                return $o ? $this->order($o, true) : ['error' => '订单不存在'];
            case 'order.create':
                if (empty($d['user_id']) || empty($d['items'])) throw new \RuntimeException('缺少 user_id 或 items');
                return Billing::createOrder((int)$d['user_id'], (array)$d['items'], [
                    'coupon' => $d['coupon'] ?? '', 'note' => $d['note'] ?? 'Cube Bridge',
                ]);
            case 'order.cancel':
                $id = (int)($d['id'] ?? 0);
                $order = Db::table('order')->where('id', $id)->find();
                if (!$order) return ['error' => '订单不存在'];
                Db::table('order')->where('id', $id)->update(['status' => 'cancelled']);
                Db::table('invoice')->where('order_id', $id)->where('status', 'unpaid')->update(['status' => 'cancelled']);
                hook('order.cancelled', ['order_id' => $id]);
                return ['id' => $id, 'cancelled' => true];
            case 'invoice.list':
                $q = Db::table('invoice')->order('id', 'desc')->limit($limit, $offset);
                if (!empty($d['user_id'])) $q->where('user_id', (int)$d['user_id']);
                if (!empty($d['status'])) $q->where('status', (string)$d['status']);
                return array_map(fn($i) => $this->invoice($i), $q->select());
            case 'invoice.get':
                $i = Db::table('invoice')->where('id', (int)($d['id'] ?? 0))->find();
                return $i ? $this->invoice($i, true) : ['error' => '账单不存在'];
            case 'invoice.create':
                return Billing::createInvoice((int)($d['user_id'] ?? 0), (array)($d['items'] ?? []), [
                    'due_days' => (int)($d['due_days'] ?? 7), 'note' => $d['note'] ?? 'Cube Bridge',
                    'send_mail' => (bool)($d['send_mail'] ?? false),
                ]);
            case 'invoice.pay':
                return Billing::markPaid((int)($d['invoice_id'] ?? 0), (string)($d['gateway'] ?? 'cube'),
                    (string)($d['trade_no'] ?? ('CUBE' . time())), (float)($d['amount'] ?? 0), 0, '魔方桥接入账');
            case 'invoice.cancel':
                $id = (int)($d['id'] ?? 0);
                Db::table('invoice')->where('id', $id)->where('status', 'unpaid')->update(['status' => 'cancelled']);
                hook('invoice.cancelled', ['invoice_id' => $id]);
                return ['id' => $id, 'cancelled' => true];
            case 'invoice.refund':
                return Billing::refund((int)($d['id'] ?? 0), (float)($d['amount'] ?? 0), (string)($d['reason'] ?? 'Bridge 退款'));
            case 'host.list':
                $q = Db::table('host')->order('id', 'desc')->limit($limit, $offset);
                if (!empty($d['user_id'])) $q->where('user_id', (int)$d['user_id']);
                if (!empty($d['status'])) $q->where('status', (string)$d['status']);
                return array_map(fn($h) => $this->host($h), $q->select());
            case 'host.get':
                $h = Db::table('host')->where('id', (int)($d['id'] ?? 0))->find();
                return $h ? $this->host($h, true) : ['error' => '服务不存在'];
            case 'host.action':
                $id = (int)($d['id'] ?? 0);
                return match ((string)($d['action'] ?? '')) {
                    'create' => Provision::create($id),
                    'suspend' => Provision::suspend($id),
                    'unsuspend' => Provision::unsuspend($id),
                    'terminate' => Provision::terminate($id),
                    'password' => Provision::changePassword($id, (string)($d['password'] ?? '')),
                    'renew' => Billing::renewHost($id, (string)($d['cycle'] ?? 'monthly')) ? ['ok' => true, 'msg' => '续费完成'] : ['ok' => false, 'error' => '续费失败'],
                    'upgrade' => Provision::changePackage($id),
                    'usage' => Provision::usage($id),
                    'login' => Provision::loginUrl($id),
                    default => ['ok' => false, 'error' => '未知操作'],
                };
            case 'domain.list':
                $q = Db::table('domain')->order('id', 'desc')->limit($limit, $offset);
                if (!empty($d['user_id'])) $q->where('user_id', (int)$d['user_id']);
                if (!empty($d['status'])) $q->where('status', (string)$d['status']);
                return array_map(fn($x) => [
                    'id' => (int)$x['id'], 'domain' => $x['domain'], 'user_id' => (int)$x['user_id'],
                    'status' => $x['status'], 'expire_date' => $x['expire_date'], 'registrar' => $x['registrar'],
                    'auto_renew' => (int)$x['auto_renew'],
                ], $q->select());
            case 'domain.get':
                $x = Db::table('domain')->where('id', (int)($d['id'] ?? 0))->find()
                    ?: Db::table('domain')->where('domain', (string)($d['domain'] ?? ''))->find();
                if (!$x) return ['error' => '域名不存在'];
                return ['id' => (int)$x['id'], 'domain' => $x['domain'], 'user_id' => (int)$x['user_id'],
                    'status' => $x['status'], 'registrar' => $x['registrar'], 'reg_date' => $x['reg_date'],
                    'expire_date' => $x['expire_date'], 'auto_renew' => (int)$x['auto_renew'],
                    'lock' => (int)$x['lock'], 'privacy' => (int)$x['privacy'],
                    'ns' => json_decode((string)$x['ns'], true) ?: []];
            case 'domain.action':
                $id = (int)($d['id'] ?? 0);
                return match ((string)($d['action'] ?? '')) {
                    'register' => DomainService::register($id),
                    'renew' => DomainService::renew($id, (int)($d['years'] ?? 1)),
                    'sync' => DomainService::sync($id),
                    'ns' => DomainService::setNs($id, (array)($d['ns'] ?? [])),
                    'lock' => DomainService::setLock($id, (bool)($d['enable'] ?? true)),
                    'privacy' => DomainService::setPrivacy($id, (bool)($d['enable'] ?? true)),
                    'epp' => DomainService::getEpp($id),
                    'dns.get' => DomainService::dnsGet($id),
                    'dns.set' => DomainService::dnsSet($id, (array)($d['records'] ?? [])),
                    default => ['ok' => false, 'error' => '未知操作'],
                };
            case 'ticket.list':
                $q = Db::table('ticket')->order('id', 'desc')->limit($limit, $offset);
                if (!empty($d['user_id'])) $q->where('user_id', (int)$d['user_id']);
                if (!empty($d['status'])) $q->where('status', (string)$d['status']);
                return array_map(fn($t) => ['id' => (int)$t['id'], 'user_id' => (int)$t['user_id'],
                    'subject' => $t['subject'], 'status' => $t['status'], 'priority' => $t['priority'],
                    'last_reply_at' => $t['last_reply_at'], 'created_at' => $t['created_at']], $q->select());
            case 'ticket.get':
                $id = (int)($d['id'] ?? 0);
                $t = Db::table('ticket')->where('id', $id)->find();
                if (!$t) return ['error' => '工单不存在'];
                return ['id' => $id, 'user_id' => (int)$t['user_id'], 'subject' => $t['subject'],
                    'status' => $t['status'], 'priority' => $t['priority'], 'created_at' => $t['created_at'],
                    'replies' => Db::table('ticket_reply')->where('ticket_id', $id)->where('is_internal', 0)->order('id')->select()];
            case 'ticket.create':
                $uid = (int)($d['user_id'] ?? 0);
                if (!Db::table('user')->where('id', $uid)->exists()) return ['error' => '客户不存在'];
                $subject = trim((string)($d['subject'] ?? ''));
                $message = trim((string)($d['message'] ?? ''));
                if ($subject === '' || $message === '') return ['error' => '主题与内容不能为空'];
                $id = Db::table('ticket')->insert([
                    'user_id' => $uid, 'dept_id' => (int)($d['dept_id'] ?? 1), 'subject' => $subject,
                    'status' => 'open', 'priority' => (string)($d['priority'] ?? 'normal'),
                    'last_reply_at' => now(), 'created_at' => now(),
                ]);
                Db::table('ticket_reply')->insert(['ticket_id' => $id, 'user_id' => $uid, 'admin_id' => 0,
                    'message' => $message, 'created_at' => now()]);
                hook('ticket.created', ['ticket_id' => $id, 'user_id' => $uid]);
                return ['id' => $id, 'ticket_id' => $id];
            case 'ticket.reply':
                $id = (int)($d['id'] ?? 0);
                $t = Db::table('ticket')->where('id', $id)->find();
                if (!$t) return ['error' => '工单不存在'];
                $message = trim((string)($d['message'] ?? ''));
                if ($message === '') return ['error' => '回复内容不能为空'];
                $adminId = (int)($d['admin_id'] ?? 0);
                Db::table('ticket_reply')->insert([
                    'ticket_id' => $id, 'user_id' => $adminId ? 0 : (int)$t['user_id'], 'admin_id' => $adminId,
                    'message' => $message, 'is_internal' => (int)($d['internal'] ?? 0), 'created_at' => now(),
                ]);
                Db::table('ticket')->where('id', $id)->update([
                    'status' => $adminId ? 'answered' : 'customer_reply', 'last_reply_at' => now(),
                ]);
                hook('ticket.replied', ['ticket_id' => $id, 'admin_id' => $adminId]);
                return ['id' => $id, 'ticket_id' => $id];
            case 'ticket.close':
                $id = (int)($d['id'] ?? 0);
                Db::table('ticket')->where('id', $id)->update(['status' => 'closed']);
                hook('ticket.closed', ['ticket_id' => $id]);
                return ['id' => $id, 'closed' => true];
            default:
                return ['error' => '不支持的操作: ' . $action];
        }
    }

    protected function page(array $d): array
    {
        $limit = max(1, min(500, (int)($d['limit'] ?? 50)));
        $offset = max(0, (int)($d['offset'] ?? 0));
        return [$limit, $offset];
    }

    protected function client(array $u): array
    {
        return [
            'id' => (int)$u['id'], 'email' => $u['email'], 'name' => $u['name'], 'company' => $u['company'],
            'phone' => $u['phone'], 'balance' => (float)$u['balance'], 'currency' => $u['currency'],
            'status' => (int)$u['status'], 'created_at' => $u['created_at'],
        ];
    }

    protected function clientCreate(array $d): array
    {
        $email = strtolower(trim((string)($d['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \RuntimeException('邮箱无效');
        if (Db::table('user')->where('email', $email)->exists()) throw new \RuntimeException('邮箱已存在');
        $password = (string)($d['password'] ?? generate_password(12));
        $id = Db::table('user')->insert([
            'email' => $email, 'password' => password_hash($password, PASSWORD_DEFAULT),
            'name' => (string)($d['name'] ?? $email), 'company' => (string)($d['company'] ?? ''),
            'phone' => (string)($d['phone'] ?? ''), 'country' => (string)($d['country'] ?? 'CN'),
            'currency' => (string)($d['currency'] ?? cfg('currency', 'CNY')), 'status' => 1, 'email_verified' => 1,
            'api_key' => 'ice_' . random_str(40), 'affiliate_code' => random_str(10),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return ['id' => $id, 'password' => $password];
    }

    protected function clientUpdate(array $d): array
    {
        $id = (int)($d['id'] ?? 0);
        if (!Db::table('user')->where('id', $id)->exists()) throw new \RuntimeException('客户不存在');
        $data = [];
        foreach (['name', 'company', 'phone', 'country', 'province', 'city', 'address', 'postcode'] as $f) {
            if (isset($d[$f])) $data[$f] = (string)$d[$f];
        }
        if (!empty($d['password'])) $data['password'] = password_hash((string)$d['password'], PASSWORD_DEFAULT);
        if ($data) Db::table('user')->where('id', $id)->update($data + ['updated_at' => now()]);
        return ['id' => $id];
    }

    protected function order(array $o, bool $detail = false): array
    {
        $out = ['id' => (int)$o['id'], 'order_no' => $o['order_no'], 'user_id' => (int)$o['user_id'],
            'total' => (float)$o['total'], 'status' => $o['status'], 'created_at' => $o['created_at']];
        if ($detail) $out['items'] = Db::table('order_item')->where('order_id', $o['id'])->select();
        return $out;
    }

    protected function invoice(array $i, bool $detail = false): array
    {
        $out = ['id' => (int)$i['id'], 'invoice_no' => $i['invoice_no'], 'user_id' => (int)$i['user_id'],
            'total' => (float)$i['total'], 'paid' => (float)$i['paid'], 'due' => round((float)$i['total'] - (float)$i['paid'], 2),
            'status' => $i['status'], 'currency' => $i['currency'],
            'due_at' => $i['due_at'], 'created_at' => $i['created_at']];
        if ($detail) {
            $out['items'] = Db::table('invoice_item')->where('invoice_id', $i['id'])->select();
            $out['transactions'] = Db::table('transaction')->where('invoice_id', $i['id'])->order('id')->select();
            $out['client'] = ($u = Db::table('user')->where('id', $i['user_id'])->find()) ? $this->client($u) : null;
        }
        return $out;
    }

    protected function host(array $h, bool $detail = false): array
    {
        $out = ['id' => (int)$h['id'], 'user_id' => (int)$h['user_id'], 'domain' => $h['domain'],
            'product_id' => (int)$h['product_id'], 'status' => $h['status'], 'module' => $h['module'],
            'next_due' => $h['next_due'], 'ip' => $h['ip'], 'username' => $h['username'],
            'auto_renew' => (int)($h['auto_renew'] ?? 1), 'cancel_at' => $h['cancel_at'] ?? null];
        if ($detail) {
            $out['created_at'] = $h['created_at'];
            $out['product'] = Db::table('product')->where('id', $h['product_id'])->find();
            $out['server_id'] = (int)$h['server_id'];
            $out['remote_id'] = $h['remote_id'];
            $out['notes'] = $h['notes'];
            $out['usage'] = Provision::usage((int)$h['id']);
        }
        return $out;
    }

    protected function ok($data, int $code = 200): Response
    {
        return Response::json(['code' => 0, 'msg' => 'ok', 'data' => $data], $code);
    }

    protected function fail(string $msg, int $code = 400): Response
    {
        return Response::json(['code' => $code, 'msg' => $msg, 'data' => null], $code);
    }
}
