<?php
/**
 * WHMCS 兼容 API（双向对接的服务端）
 * 入口：POST /api/whmcs  identifier / secret / action / responsetype=json
 */
namespace app\controller\api;

use app\service\Billing;
use app\service\DomainService;
use app\service\Mailer;
use app\service\Provision;
use think\Controller;
use think\Db;
use think\Response;

class Whmcs extends Controller
{
    protected string $theme = 'default';

    public function index(): Response
    {
        if ((string)cfg('api_whmcs_enabled', '0') !== '1') return $this->fail('WHMCS API 未启用');
        $identifier = (string)$this->request->param('identifier');
        $secret = (string)$this->request->param('secret');
        if (!hash_equals((string)cfg('api_whmcs_identifier', ''), $identifier)
            || !hash_equals((string)cfg('api_whmcs_secret', ''), $secret)
            || $identifier === '') {
            return $this->fail('认证失败');
        }
        $action = (string)$this->request->param('action');
        try {
            return $this->dispatch($action);
        } catch (\Throwable $e) {
            log_write('api', 'WHMCS ' . $action . ': ' . $e->getMessage());
            return $this->fail($e->getMessage());
        }
    }

    protected function dispatch(string $action): Response
    {
        switch ($action) {
            case 'GetClients': return $this->getClients();
            case 'GetClientsDetails': return $this->getClientDetails();
            case 'AddClient': return $this->addClient();
            case 'UpdateClient': return $this->updateClient();
            case 'GetOrders': return $this->getOrders();
            case 'GetOrder': return $this->getOrder();
            case 'AddOrder': return $this->addOrder();
            case 'AcceptOrder': return $this->acceptOrder();
            case 'GetInvoices': return $this->getInvoices();
            case 'GetInvoice': return $this->getInvoice();
            case 'CreateInvoice': return $this->createInvoice();
            case 'AddInvoicePayment': return $this->addPayment();
            case 'GetProducts': return $this->getProducts();
            case 'GetTLDPricing': return $this->getTldPricing();
            case 'GetCurrencies': return $this->getCurrencies();
            case 'GetPaymentMethods': return $this->getPaymentMethods();
            case 'GetStats': return $this->getStats();
            case 'GetClientsProducts': return $this->getClientsProducts();
            case 'GetClientsDomains': return $this->getClientsDomains();
            case 'UpdateClientProduct': return $this->updateClientProduct();
            case 'GetDomains': return $this->getDomains();
            case 'DomainRegister': return $this->domainRegister();
            case 'DomainRenew': return $this->domainRenew();
            case 'DomainTransfer': return $this->domainTransfer();
            case 'GetTickets': return $this->getTickets();
            case 'GetTicket': return $this->getTicket();
            case 'OpenTicket': return $this->openTicket();
            case 'AddTicketReply': return $this->addTicketReply();
            case 'CreateHost': return $this->createHost();
            case 'ModuleCreate': return $this->module('create');
            case 'ModuleSuspend': return $this->module('suspend');
            case 'ModuleUnsuspend': return $this->module('unsuspend');
            case 'ModuleTerminate': return $this->module('terminate');
            case 'ModuleChangePassword': return $this->modulePassword();
            case 'Ping': return $this->ok(['version' => \think\App::version()]);
            default: return $this->fail('不支持的操作: ' . $action);
        }
    }

    protected function ok(array $data): Response
    {
        return Response::json(array_merge(['result' => 'success'], $data));
    }

    protected function fail(string $message): Response
    {
        return Response::json(['result' => 'error', 'message' => $message]);
    }

    protected function limit(): array
    {
        $limit = $this->request->int('limitnum', $this->request->int('limit', 25));
        $start = $this->request->int('limitstart', $this->request->int('offset', 0));
        return [max(1, min(200, $limit)), max(0, $start)];
    }

    protected function clientFormat(array $u): array
    {
        [$first, $last] = array_pad(preg_split('/\s+/', trim($u['name'] ?: 'Client')), 2, '');
        return [
            'id' => (int)$u['id'], 'firstname' => $first, 'lastname' => $last ?: $first,
            'companyname' => $u['company'], 'email' => $u['email'], 'phonenumber' => $u['phone'],
            'address1' => $u['address'], 'city' => $u['city'], 'state' => $u['province'],
            'postcode' => $u['postcode'], 'country' => $u['country'],
            'status' => (int)$u['status'] === 1 ? 'Active' : 'Inactive',
            'credit' => (float)$u['balance'], 'datecreated' => $u['created_at'], 'currency_code' => $u['currency'],
        ];
    }

    protected function getClients(): Response
    {
        [$limit, $start] = $this->limit();
        $q = Db::table('user')->order('id', 'desc')->limit($limit, $start);
        $search = (string)$this->request->param('search', '');
        if ($search !== '') $q->whereRaw('(email LIKE ? OR name LIKE ? OR company LIKE ?)', ['%' . $search . '%', '%' . $search . '%', '%' . $search . '%']);
        $countQ = Db::table('user');
        if ($search !== '') $countQ->whereRaw('(email LIKE ? OR name LIKE ? OR company LIKE ?)', ['%' . $search . '%', '%' . $search . '%', '%' . $search . '%']);
        $rows = $q->select();
        return $this->ok([
            'totalresults' => $countQ->count(),
            'start' => $start, 'limit' => $limit,
            'clients' => array_map([$this, 'clientFormat'], $rows),
        ]);
    }

    protected function findClient(): ?array
    {
        $id = $this->request->int('clientid', $this->request->int('userid'));
        if ($id) return Db::table('user')->where('id', $id)->find();
        $email = (string)$this->request->param('email', '');
        if ($email !== '') return Db::table('user')->where('email', $email)->find();
        return null;
    }

    protected function getClientDetails(): Response
    {
        $u = $this->findClient();
        if (!$u) return $this->fail('客户不存在');
        $client = $this->clientFormat($u);
        $client['stats'] = [
            'products' => (int)Db::table('host')->where('user_id', $u['id'])->whereIn('status', ['active', 'suspended', 'pending'])->count(),
            'domains' => (int)Db::table('domain')->where('user_id', $u['id'])->count(),
            'unpaid_invoices' => (int)Db::table('invoice')->where(['user_id' => $u['id'], 'status' => 'unpaid'])->count(),
            'balance' => (float)$u['balance'],
        ];
        $client['customfields'] = $this->clientCustomFields((int)$u['id']);
        return $this->ok(['client' => $client]);
    }

    protected function clientCustomFields(int $userId): array
    {
        if (!class_exists('\app\service\CustomFields')) return [];
        $out = [];
        foreach (\app\service\CustomFields::fields('client', 'all') as $field) {
            $out[] = [
                'id' => (int)$field['id'], 'name' => $field['name'], 'value' => (string)\app\service\CustomFields::value('client', $userId, $field['name'], ''),
            ];
        }
        return $out;
    }

    protected function addClient(): Response
    {
        $email = strtolower(trim((string)$this->request->param('email')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return $this->fail('邮箱无效');
        if (Db::table('user')->where('email', $email)->exists()) return $this->fail('邮箱已存在');
        $password = (string)$this->request->param('password2') ?: generate_password(12);
        $name = trim((string)$this->request->param('firstname') . ' ' . (string)$this->request->param('lastname'));
        $id = Db::table('user')->insert([
            'email' => $email, 'password' => password_hash($password, PASSWORD_DEFAULT),
            'name' => $name ?: $email, 'company' => (string)$this->request->param('companyname'),
            'phone' => (string)$this->request->param('phonenumber'),
            'address' => (string)$this->request->param('address1'), 'city' => (string)$this->request->param('city'),
            'province' => (string)$this->request->param('state'), 'postcode' => (string)$this->request->param('postcode'),
            'country' => (string)$this->request->param('country', 'CN'), 'currency' => cfg('currency', 'CNY'),
            'status' => 1, 'email_verified' => 1, 'api_key' => 'ice_' . random_str(40),
            'affiliate_code' => random_str(10), 'created_at' => now(), 'updated_at' => now(),
        ]);
        Mailer::sendTemplate('welcome', $email, ['name' => $name ?: $email]);
        return $this->ok(['clientid' => $id, 'password' => $password]);
    }

    protected function updateClient(): Response
    {
        $u = $this->findClient();
        if (!$u) return $this->fail('客户不存在');
        $data = [];
        foreach (['companyname' => 'company', 'phonenumber' => 'phone', 'address1' => 'address',
                     'city' => 'city', 'state' => 'province', 'postcode' => 'postcode', 'country' => 'country'] as $from => $to) {
            $v = $this->request->param($from);
            if ($v !== null) $data[$to] = (string)$v;
        }
        $first = (string)$this->request->param('firstname');
        $last = (string)$this->request->param('lastname');
        if ($first !== '' || $last !== '') $data['name'] = trim($first . ' ' . $last);
        if ($data) Db::table('user')->where('id', $u['id'])->update($data + ['updated_at' => now()]);
        return $this->ok(['clientid' => (int)$u['id']]);
    }

    protected function orderStatus(string $s): string
    {
        return ['pending' => 'Pending', 'paid' => 'Paid', 'active' => 'Active', 'cancelled' => 'Cancelled',
            'fraud' => 'Fraud', 'refunded' => 'Refunded'][$s] ?? ucfirst($s);
    }

    protected function getOrders(): Response
    {
        [$limit, $start] = $this->limit();
        $q = Db::table('order')->order('id', 'desc')->limit($limit, $start);
        $countQ = Db::table('order');
        $clientId = $this->request->int('clientid', $this->request->int('userid'));
        if ($clientId) { $q->where('user_id', $clientId); $countQ->where('user_id', $clientId); }
        $status = (string)$this->request->param('status', '');
        if ($status !== '') {
            $q->where('status', strtolower($status));
            $countQ->where('status', strtolower($status));
        }
        $rows = $q->select();
        $orders = [];
        foreach ($rows as $o) {
            $orders[] = [
                'id' => (int)$o['id'], 'ordernum' => (int)$o['id'], 'userid' => (int)$o['user_id'],
                'date' => $o['created_at'], 'amount' => (float)$o['total'], 'status' => $this->orderStatus($o['status']),
                'invoiceid' => (int)Db::table('invoice')->where('order_id', $o['id'])->value('id', 0),
            ];
        }
        return $this->ok(['totalresults' => $countQ->count(), 'start' => $start, 'limit' => $limit, 'orders' => ['order' => $orders]]);
    }

    protected function getOrder(): Response
    {
        $id = $this->request->int('orderid', $this->request->int('id'));
        $o = Db::table('order')->where('id', $id)->find();
        if (!$o) return $this->fail('订单不存在');
        $items = [];
        foreach (Db::table('order_item')->where('order_id', $id)->select() as $item) {
            $items[] = [
                'id' => (int)$item['id'], 'type' => $item['type'], 'domain' => $item['domain'],
                'productid' => (int)$item['product_id'], 'billingcycle' => $item['cycle'],
                'qty' => (int)$item['qty'], 'amount' => (float)$item['amount'],
                'setupfee' => (float)$item['setup_fee'], 'status' => $item['status'] ?? 'pending',
                'hostid' => (int)$item['host_id'], 'domainid' => (int)$item['domain_id'],
            ];
        }
        return $this->ok(['order' => [
            'id' => (int)$o['id'], 'ordernum' => (int)$o['id'], 'userid' => (int)$o['user_id'],
            'amount' => (float)$o['total'], 'status' => $this->orderStatus($o['status']), 'date' => $o['created_at'],
            'invoiceid' => (int)Db::table('invoice')->where('order_id', $o['id'])->value('id', 0),
            'notes' => (string)$o['note'], 'items' => $items,
        ]]);
    }

    protected function addOrder(): Response
    {
        $clientId = $this->request->int('clientid', $this->request->int('userid'));
        if (!Db::table('user')->where('id', $clientId)->exists()) return $this->fail('客户不存在');
        $pids = (array)$this->request->param('pid', []);
        $domains = (array)$this->request->param('domain', []);
        $cycles = (array)$this->request->param('billingcycle', []);
        $qtys = (array)$this->request->param('qty', []);
        $configs = (array)$this->request->param('configoptions', []);
        $items = [];
        foreach ($pids as $i => $pid) {
            $item = [
                'product_id' => (int)$pid, 'domain' => (string)($domains[$i] ?? ''),
                'cycle' => (string)($cycles[$i] ?? 'monthly'), 'qty' => max(1, (int)($qtys[$i] ?? 1)),
            ];
            if (isset($configs[$i])) {
                $raw = (string)$configs[$i];
                $decoded = base64_decode($raw, true);
                $opts = $decoded !== false ? json_decode($decoded, true) : json_decode($raw, true);
                if (is_array($opts)) {
                    $ids = [];
                    foreach ($opts as $v) if (is_numeric($v)) $ids[] = (int)$v;
                    if ($ids) $item['options'] = $ids;
                }
            }
            $items[] = $item;
        }
        if (!$items) return $this->fail('缺少订单项目');
        $res = Billing::createOrder($clientId, $items, [
            'coupon' => (string)$this->request->param('promo', ''),
            'note' => (string)$this->request->param('notes', 'WHMCS AddOrder'),
        ]);
        return $this->ok([
            'orderid' => $res['order_id'], 'invoiceid' => $res['invoice_id'],
            'total' => $res['total'], 'ordernum' => $res['order_no'],
        ]);
    }

    protected function acceptOrder(): Response
    {
        $id = $this->request->int('orderid');
        $order = Db::table('order')->where('id', $id)->find();
        if (!$order) return $this->fail('订单不存在');
        $invoice = Db::table('invoice')->where('order_id', $id)->find();
        if ($invoice && $invoice['status'] !== 'paid') {
            $due = (float)$invoice['total'] - (float)$invoice['paid'];
            Billing::markPaid((int)$invoice['id'], 'whmcs', 'WHMCS' . $id, $due, 0, 'WHMCS AcceptOrder');
        }
        Billing::activateOrder($id);
        return $this->ok(['orderid' => $id]);
    }

    protected function invoiceStatus(string $s): string
    {
        return ['unpaid' => 'Unpaid', 'paid' => 'Paid', 'cancelled' => 'Cancelled', 'refunded' => 'Refunded'][$s] ?? ucfirst($s);
    }

    protected function getInvoices(): Response
    {
        [$limit, $start] = $this->limit();
        $q = Db::table('invoice')->order('id', 'desc')->limit($limit, $start);
        $countQ = Db::table('invoice');
        $clientId = $this->request->int('clientid', $this->request->int('userid'));
        if ($clientId) { $q->where('user_id', $clientId); $countQ->where('user_id', $clientId); }
        $status = (string)$this->request->param('status', '');
        if ($status !== '') {
            $q->where('status', strtolower($status));
            $countQ->where('status', strtolower($status));
        }
        $rows = $q->select();
        $invoices = [];
        foreach ($rows as $i) {
            $invoices[] = [
                'id' => (int)$i['id'], 'invoicenum' => $i['invoice_no'], 'userid' => (int)$i['user_id'],
                'date' => $i['created_at'], 'duedate' => $i['due_at'], 'total' => (float)$i['total'],
                'balance' => round((float)$i['total'] - (float)$i['paid'], 2),
                'status' => $this->invoiceStatus($i['status']),
            ];
        }
        return $this->ok(['totalresults' => $countQ->count(), 'start' => $start, 'limit' => $limit, 'invoices' => ['invoice' => $invoices]]);
    }

    protected function getInvoice(): Response
    {
        $id = $this->request->int('invoiceid');
        $i = Db::table('invoice')->where('id', $id)->find();
        if (!$i) return $this->fail('账单不存在');
        $items = [];
        foreach (Db::table('invoice_item')->where('invoice_id', $id)->select() as $item) {
            $items[] = ['id' => (int)$item['id'], 'description' => $item['description'],
                'amount' => (float)$item['amount'], 'qty' => (int)$item['qty']];
        }
        $transactions = [];
        foreach (Db::table('transaction')->where('invoice_id', $id)->order('id')->select() as $tx) {
            $transactions[] = ['id' => (int)$tx['id'], 'gateway' => $tx['gateway'], 'transid' => $tx['trade_no'],
                'amount' => (float)$tx['amount'], 'date' => $tx['created_at'], 'status' => $tx['status']];
        }
        $user = Db::table('user')->where('id', $i['user_id'])->find();
        return $this->ok(['invoiceid' => $id, 'invoicenum' => $i['invoice_no'], 'userid' => (int)$i['user_id'],
            'status' => $this->invoiceStatus($i['status']), 'total' => (float)$i['total'],
            'balance' => round((float)$i['total'] - (float)$i['paid'], 2), 'paid' => (float)$i['paid'],
            'date' => $i['created_at'], 'duedate' => $i['due_at'], 'currency' => $i['currency'],
            'client' => $user ? $this->clientFormat($user) : null,
            'items' => ['item' => $items], 'transactions' => ['transaction' => $transactions]]);
    }

    protected function createInvoice(): Response
    {
        $clientId = $this->request->int('userid', $this->request->int('clientid'));
        $desc = (array)$this->request->param('itemdescription', []);
        $amounts = (array)$this->request->param('itemamount', []);
        $lines = [];
        foreach ($desc as $i => $d) {
            if ((string)$d === '') continue;
            $lines[] = ['description' => (string)$d, 'amount' => (float)($amounts[$i] ?? 0), 'qty' => 1];
        }
        if (!$lines) return $this->fail('缺少账单项目');
        $invoice = Billing::createInvoice($clientId, $lines, [
            'send_mail' => (bool)$this->request->int('sendinvoice'),
            'due_days' => $this->request->int('due_days', 7),
        ]);
        return $this->ok(['invoiceid' => $invoice['id'], 'total' => $invoice['total']]);
    }

    protected function addPayment(): Response
    {
        $id = $this->request->int('invoiceid');
        $amount = (float)$this->request->param('amount');
        $gateway = (string)$this->request->param('gateway', 'whmcs');
        $transId = (string)$this->request->param('transid', 'WHMCS-' . $id . '-' . time());
        $res = Billing::markPaid($id, $gateway, $transId, $amount, 0, 'WHMCS AddInvoicePayment');
        return !empty($res['ok']) ? $this->ok(['invoiceid' => $id]) : $this->fail($res['error'] ?? '入账失败');
    }

    protected function getProducts(): Response
    {
        $products = [];
        $whmcsCycles = ['monthly' => 'monthly', 'quarterly' => 'quarterly', 'semiannual' => 'semiannually',
            'annual' => 'annually', 'biennial' => 'biennially', 'triennial' => 'triennially'];
        $setupKey = ['monthly' => 'msetupfee', 'quarterly' => 'qsetupfee', 'semiannual' => 'ssetupfee',
            'annual' => 'asetupfee', 'biennial' => 'bsetupfee', 'triennial' => 'tsetupfee'];
        foreach (Db::table('product')->where('status', 1)->order('sort')->select() as $p) {
            $pricing = [];
            $standard = [];
            $currency = base_currency();
            foreach (Db::table('pricing')->where('product_id', $p['id'])->where('enabled', 1)->select() as $pr) {
                $pricing[$pr['cycle']] = (float)$pr['price'];
                $standard['pricing'][$currency][$whmcsCycles[$pr['cycle']] ?? $pr['cycle']] = (float)$pr['price'];
                $standard['pricing'][$currency][$setupKey[$pr['cycle']] ?? 'msetupfee'] = (float)$pr['setup_fee'];
            }
            if (isset($standard['pricing'][$currency])) {
                $standard['pricing'][$currency]['prefix'] = '';
                $standard['pricing'][$currency]['suffix'] = '';
            }
            $products[] = [
                'id' => (int)$p['id'], 'pid' => (int)$p['id'], 'name' => $p['name'],
                'type' => $p['type'], 'module' => $p['module'] ?: 'manual',
                'servertype' => $p['type'] === 'domain' ? 'domain' : ($p['type'] === 'vps' ? 'server' : 'hostingaccount'),
                'paytype' => 'recurring',
                'description' => strip_tags((string)$p['description']),
                'pricing' => $pricing,
                'stockcontrol' => (int)$p['stock'] > 0 ? 'on' : '',
                'qty' => (int)$p['stock'],
                'hidden' => (int)$p['hidden'],
                'productgroup' => (int)$p['group_id'],
                'groupname' => (string)Db::table('product_group')->where('id', $p['group_id'])->value('name', '默认'),
            ] + $standard;
        }
        return $this->ok(['products' => ['product' => $products], 'totalresults' => count($products)]);
    }

    protected function getCurrencies(): Response
    {
        $rows = Db::table('currency')->order('default', 'desc')->order('code')->select();
        $out = [];
        foreach ($rows as $c) {
            $out[] = ['id' => (int)$c['id'], 'code' => $c['code'], 'prefix' => $c['symbol'], 'suffix' => '',
                'format' => (int)$c['prefix'] === 1 ? 1 : 2, 'rate' => (float)$c['rate'], 'default' => (int)$c['default']];
        }
        return $this->ok(['currencies' => ['currency' => $out], 'default' => base_currency()]);
    }

    protected function getPaymentMethods(): Response
    {
        $out = [];
        foreach (\think\Plugin::discover('gateway') as $id => $info) {
            $record = \think\Plugin::record('gateway', $id);
            if (!$record || (int)$record['status'] !== 1) continue;
            $out[] = ['gateway' => $id, 'name' => $info['title'] ?? $id, 'description' => $info['description'] ?? ''];
        }
        $out[] = ['gateway' => 'balance', 'name' => '账户余额', 'description' => '余额支付'];
        return $this->ok(['paymentmethods' => ['paymentmethod' => $out]]);
    }

    protected function getStats(): Response
    {
        $monthStart = date('Y-m-01 00:00:00');
        return $this->ok([
            'clients' => (int)Db::table('user')->where('status', 1)->count(),
            'orders' => (int)Db::table('order')->count(),
            'unpaid_invoices' => (int)Db::table('invoice')->where('status', 'unpaid')->count(),
            'services' => (int)Db::table('host')->whereIn('status', ['active', 'suspended'])->count(),
            'domains' => (int)Db::table('domain')->where('status', 'active')->count(),
            'tickets_open' => (int)Db::table('ticket')->whereIn('status', ['open', 'customer_reply'])->count(),
            'revenue_this_month' => (float)Db::table('transaction')->where('status', 'success')
                ->where('invoice_id', '>', 0)->whereRaw('created_at >= ?', [$monthStart])->sum('amount'),
        ]);
    }

    protected function getClientsProducts(): Response
    {
        [$limit, $start] = $this->limit();
        $q = Db::table('host')->order('id', 'desc')->limit($limit, $start);
        $countQ = Db::table('host');
        $clientId = $this->request->int('clientid', $this->request->int('userid'));
        if ($clientId) { $q->where('user_id', $clientId); $countQ->where('user_id', $clientId); }
        $serviceId = $this->request->int('serviceid');
        if ($serviceId) { $q->where('id', $serviceId); $countQ->where('id', $serviceId); }
        $domain = (string)$this->request->param('domain', '');
        if ($domain !== '') { $q->where('domain', $domain); $countQ->where('domain', $domain); }
        $status = (string)$this->request->param('status', '');
        if ($status !== '') { $q->where('status', strtolower($status)); $countQ->where('status', strtolower($status)); }
        $rows = $q->select();
        $products = [];
        foreach ($rows as $h) {
            $product = Db::table('product')->where('id', $h['product_id'])->find();
            $products[] = [
                'id' => (int)$h['id'], 'serviceid' => (int)$h['id'], 'userid' => (int)$h['user_id'],
                'pid' => (int)$h['product_id'], 'productid' => (int)$h['product_id'],
                'name' => $product['name'] ?? $h['domain'], 'domain' => $h['domain'],
                'username' => $h['username'], 'password' => '', 'status' => ucfirst($h['status']),
                'billingcycle' => $h['cycle'], 'nextduedate' => $h['next_due'],
                'regdate' => $h['created_at'], 'serverid' => (int)$h['server_id'],
                'servertype' => $product['module'] ?? 'manual', 'module' => $product['module'] ?? 'manual',
                'ipaddress' => $h['ip'], 'remoteid' => $h['remote_id'],
            ];
        }
        return $this->ok(['totalresults' => $countQ->count(), 'start' => $start, 'limit' => $limit,
            'products' => ['product' => $products]]);
    }

    protected function getClientsDomains(): Response
    {
        [$limit, $start] = $this->limit();
        $q = Db::table('domain')->order('id', 'desc')->limit($limit, $start);
        $countQ = Db::table('domain');
        $clientId = $this->request->int('clientid', $this->request->int('userid'));
        if ($clientId) { $q->where('user_id', $clientId); $countQ->where('user_id', $clientId); }
        $rows = $q->select();
        $domains = [];
        foreach ($rows as $d) {
            $domains[] = [
                'id' => (int)$d['id'], 'domainid' => (int)$d['id'], 'userid' => (int)$d['user_id'],
                'domain' => $d['domain'], 'registrar' => $d['registrar'],
                'registrationdate' => $d['reg_date'], 'nextduedate' => $d['next_due'],
                'expirydate' => $d['expire_date'], 'status' => ucfirst($d['status']),
                'autorenew' => (int)$d['auto_renew'], 'donotrenew' => (int)$d['auto_renew'] === 1 ? 0 : 1,
                'idprotection' => (int)$d['privacy'], 'locked' => (int)$d['lock'],
            ];
        }
        return $this->ok(['totalresults' => $countQ->count(), 'start' => $start, 'limit' => $limit,
            'domains' => ['domain' => $domains]]);
    }

    protected function updateClientProduct(): Response
    {
        $id = $this->request->int('serviceid', $this->request->int('id'));
        $host = $id ? Db::table('host')->where('id', $id)->find() : null;
        if (!$host) return $this->fail('服务不存在');
        $data = [];
        $due = (string)$this->request->param('nextduedate', '');
        if ($due !== '') {
            $ts = strtotime($due);
            if (!$ts) return $this->fail('到期时间格式不正确');
            $data['next_due'] = date('Y-m-d H:i:s', $ts);
        }
        $status = (string)$this->request->param('status', '');
        if ($status !== '') {
            $map = ['active' => 'active', 'suspended' => 'suspended', 'terminated' => 'terminated',
                'cancelled' => 'cancelled', 'pending' => 'pending', 'fraud' => 'suspended'];
            $key = strtolower($status);
            if (!isset($map[$key])) return $this->fail('未知状态');
            $data['status'] = $map[$key];
        }
        foreach (['domain' => 'domain', 'username' => 'username'] as $f => $field) {
            $v = $this->request->param($f);
            if ($v !== null && $v !== '') $data[$field] = (string)$v;
        }
        $password = (string)$this->request->param('password');
        if ($password !== '') {
            if (strlen($password) < 8) return $this->fail('密码至少 8 位');
            $data['password'] = encrypt_str($password);
        }
        $notes = (string)$this->request->param('notes', '');
        if ($notes !== '') $data['notes'] = $notes;
        if ($data) Db::table('host')->where('id', $id)->update($data + ['updated_at' => now()]);
        hook('host.updated', ['host_id' => $id, 'data' => $data]);
        return $this->ok(['serviceid' => $id]);
    }

    protected function getTldPricing(): Response
    {
        $out = [];
        $byCurrency = [];
        foreach (Db::table('domain_tld')->where('status', 1)->select() as $t) {
            $currency = strtoupper((string)($t['currency'] ?: base_currency()));
            $row = [
                'register' => (float)$t['register_price'], 'renew' => (float)$t['renew_price'],
                'transfer' => (float)$t['transfer_price'], 'currency' => $currency,
                'grace' => 0, 'redemption' => 0,
            ];
            $out[$t['tld']] = $row;
            $byCurrency[$currency][$t['tld']] = $row;
        }
        return $this->ok(['pricing' => $out, 'pricing_by_currency' => $byCurrency, 'default_currency' => base_currency()]);
    }

    protected function getDomains(): Response
    {
        [$limit, $start] = $this->limit();
        $q = Db::table('domain')->order('id', 'desc')->limit($limit, $start);
        $clientId = $this->request->int('clientid', $this->request->int('userid'));
        if ($clientId) $q->where('user_id', $clientId);
        $rows = $q->select();
        $domains = [];
        foreach ($rows as $d) {
            $domains[] = [
                'id' => (int)$d['id'], 'userid' => (int)$d['user_id'], 'domain' => $d['domain'],
                'registrar' => $d['registrar'], 'regdate' => $d['reg_date'],
                'expirydate' => $d['expire_date'], 'status' => ucfirst($d['status']),
                'autorenew' => (int)$d['auto_renew'],
            ];
        }
        return $this->ok(['totalresults' => Db::table('domain')->count(), 'domains' => ['domain' => $domains]]);
    }

    protected function ensureDomain(): array
    {
        $name = strtolower(trim((string)$this->request->param('domain')));
        $clientId = $this->request->int('clientid', $this->request->int('userid'));
        $row = Db::table('domain')->where('domain', $name)->find();
        if ($row) return $row;
        $tld = substr($name, strrpos($name, '.') + 1);
        $tldRow = Db::table('domain_tld')->where('tld', $tld)->find();
        $expire = date('Y-m-d H:i:s', strtotime('+1 year'));
        $id = Db::table('domain')->insert([
            'user_id' => $clientId, 'order_id' => 0, 'domain' => $name, 'tld' => $tld,
            'registrar' => $tldRow['registrar'] ?? cfg('domain_default_registrar', 'namesilo'),
            'registrar_domain_id' => '', 'status' => 'pending', 'reg_date' => now(),
            'expire_date' => $expire, 'next_due' => $expire, 'auto_renew' => 1, 'lock' => 1, 'privacy' => 0,
            'auth_code' => '', 'ns' => '[]', 'dns' => '[]', 'cycle' => 'annual',
            'price' => (float)($tldRow['register_price'] ?? 0), 'currency' => 'CNY',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return Db::table('domain')->where('id', $id)->find();
    }

    protected function domainRegister(): Response
    {
        $domain = $this->ensureDomain();
        if (!$domain) return $this->fail('无法创建域名记录');
        $res = DomainService::register((int)$domain['id']);
        return !empty($res['ok']) ? $this->ok(['domainid' => (int)$domain['id']]) : $this->fail($res['error'] ?? '注册失败');
    }

    protected function domainRenew(): Response
    {
        $domain = $this->ensureDomain();
        $res = DomainService::renew((int)$domain['id'], max(1, $this->request->int('regperiod', 1)));
        return !empty($res['ok']) ? $this->ok(['domainid' => (int)$domain['id']]) : $this->fail($res['error'] ?? '续费失败');
    }

    protected function domainTransfer(): Response
    {
        $domain = $this->ensureDomain();
        $res = DomainService::transfer((int)$domain['id'], (string)$this->request->param('eppcode'));
        return !empty($res['ok']) ? $this->ok(['domainid' => (int)$domain['id']]) : $this->fail($res['error'] ?? '转入失败');
    }

    protected function getTickets(): Response
    {
        [$limit, $start] = $this->limit();
        $q = Db::table('ticket')->order('id', 'desc')->limit($limit, $start);
        $clientId = $this->request->int('clientid', $this->request->int('userid'));
        if ($clientId) $q->where('user_id', $clientId);
        $rows = $q->select();
        $tickets = [];
        foreach ($rows as $t) {
            $tickets[] = [
                'id' => (int)$t['id'], 'tid' => (int)$t['id'], 'userid' => (int)$t['user_id'],
                'subject' => $t['subject'], 'status' => ucfirst($t['status']), 'date' => $t['created_at'],
                'deptid' => (int)$t['dept_id'],
            ];
        }
        return $this->ok(['totalresults' => Db::table('ticket')->count(), 'tickets' => ['ticket' => $tickets]]);
    }

    protected function getTicket(): Response
    {
        $id = $this->request->int('ticketid', $this->request->int('id'));
        $t = Db::table('ticket')->where('id', $id)->find();
        if (!$t) return $this->fail('工单不存在');
        $replies = [];
        foreach (Db::table('ticket_reply')->where('ticket_id', $id)->order('id')->select() as $r) {
            $replies[] = ['id' => (int)$r['id'], 'message' => $r['message'], 'date' => $r['created_at'],
                'admin' => $r['admin_id'] > 0 ? $r['admin_id'] : ''];
        }
        return $this->ok(['ticket' => [
            'id' => $id, 'subject' => $t['subject'], 'status' => ucfirst($t['status']),
            'userid' => (int)$t['user_id'], 'replies' => ['reply' => $replies],
        ]]);
    }

    protected function openTicket(): Response
    {
        $clientId = $this->request->int('clientid', $this->request->int('userid'));
        $subject = trim((string)$this->request->param('subject'));
        $message = trim((string)$this->request->param('message'));
        $deptId = $this->request->int('deptid', 1);
        if (!$subject || !$message) return $this->fail('主题与内容不能为空');
        $id = Db::table('ticket')->insert([
            'user_id' => $clientId, 'dept_id' => $deptId, 'subject' => $subject,
            'status' => 'open', 'priority' => (string)$this->request->param('priority', 'normal'),
            'last_reply_at' => now(), 'created_at' => now(),
        ]);
        Db::table('ticket_reply')->insert([
            'ticket_id' => $id, 'user_id' => $clientId, 'admin_id' => 0, 'message' => $message, 'created_at' => now(),
        ]);
        return $this->ok(['ticketid' => $id]);
    }

    protected function addTicketReply(): Response
    {
        $id = $this->request->int('ticketid');
        $ticket = Db::table('ticket')->where('id', $id)->find();
        if (!$ticket) return $this->fail('工单不存在');
        $message = trim((string)$this->request->param('message'));
        if ($message === '') return $this->fail('回复内容不能为空');
        $adminId = $this->request->int('adminid');
        Db::table('ticket_reply')->insert([
            'ticket_id' => $id, 'user_id' => $adminId ? 0 : (int)$ticket['user_id'],
            'admin_id' => $adminId, 'message' => $message, 'created_at' => now(),
        ]);
        Db::table('ticket')->where('id', $id)->update([
            'status' => $adminId ? 'answered' : 'customer_reply', 'last_reply_at' => now(),
        ]);
        return $this->ok(['ticketid' => $id]);
    }

    protected function createHost(): Response
    {
        $u = $this->findClient();
        if (!$u) {
            $email = strtolower(trim((string)$this->request->param('email')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return $this->fail('客户不存在，请传入 clientid 或有效 email');
            }
            $name = trim((string)$this->request->param('firstname') . ' ' . (string)$this->request->param('lastname'));
            $uid = Db::table('user')->insert([
                'email' => $email, 'password' => password_hash(generate_password(16), PASSWORD_DEFAULT),
                'name' => $name ?: $email, 'country' => (string)$this->request->param('country', 'CN'),
                'currency' => cfg('currency', 'CNY'), 'status' => 1, 'email_verified' => 1,
                'api_key' => 'ice_' . random_str(40), 'affiliate_code' => random_str(10),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $u = Db::table('user')->where('id', $uid)->find();
        }
        $productId = $this->request->int('productid');
        $product = Db::table('product')->where('id', $productId)->find();
        if (!$product) return $this->fail('产品不存在');
        $domain = trim((string)$this->request->param('domain'));
        if ($domain === '') return $this->fail('缺少域名');
        $cycle = (string)$this->request->param('billingcycle', 'monthly');
        if (!in_array($cycle, cycles(), true)) $cycle = 'monthly';
        $username = (string)$this->request->param('username') ?: Provision::makeUsername($domain);
        $password = (string)$this->request->param('password') ?: generate_password(14);
        $exists = Db::table('host')->where('domain', $domain)->where('user_id', $u['id'])->find();
        if ($exists) return $this->ok(['hostid' => (int)$exists['id'], 'username' => $exists['username']]);
        $hostId = Db::table('host')->insert([
            'user_id' => $u['id'], 'order_id' => 0, 'product_id' => $product['id'], 'server_id' => 0,
            'domain' => $domain, 'username' => $username, 'password' => encrypt_str($password),
            'status' => 'pending', 'module' => $product['module'], 'cycle' => $cycle,
            'next_due' => next_due($cycle), 'notes' => 'WHMCS CreateHost',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $res = $this->request->int('provision') ? Provision::create($hostId) : ['ok' => true];
        if (empty($res['ok'])) {
            return $this->ok(['hostid' => $hostId, 'username' => $username, 'password' => $password,
                'warning' => $res['error'] ?? '开通失败']);
        }
        return $this->ok(['hostid' => $hostId, 'username' => $username, 'password' => $password]);
    }

    protected function modulePassword(): Response
    {
        $host = Db::table('host')->where('domain', (string)$this->request->param('domain'))->find()
            ?: Db::table('host')->where('username', (string)$this->request->param('username'))->find();
        if (!$host) return $this->fail('服务不存在');
        $password = (string)$this->request->param('password');
        if (strlen($password) < 8) return $this->fail('密码至少 8 位');
        $res = Provision::changePassword((int)$host['id'], $password);
        return !empty($res['ok']) ? $this->ok(['hostid' => (int)$host['id']]) : $this->fail($res['error'] ?? '修改失败');
    }

    protected function module(string $action): Response
    {
        $host = Db::table('host')->where('domain', (string)$this->request->param('domain'))->find()
            ?: Db::table('host')->where('username', (string)$this->request->param('username'))->find()
            ?: Db::table('host')->where('id', $this->request->int('hostid'))->find();
        if (!$host) return $this->fail('服务不存在');
        $res = match ($action) {
            'create' => Provision::create((int)$host['id']),
            'suspend' => Provision::suspend((int)$host['id']),
            'unsuspend' => Provision::unsuspend((int)$host['id']),
            'terminate' => Provision::terminate((int)$host['id']),
            default => ['ok' => false, 'error' => '未知操作'],
        };
        return !empty($res['ok']) ? $this->ok(['hostid' => (int)$host['id']]) : $this->fail($res['error'] ?? '模块操作失败');
    }
}
