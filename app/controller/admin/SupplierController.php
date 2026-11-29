<?php
/**
 * 后台：货源 / 上游供应商
 */
namespace app\controller\admin;

use app\service\Supplier;
use think\Db;
use think\Response;

class SupplierController extends Base
{
    protected string $perm = 'supplier';

    public function index(): Response
    {
        $suppliers = Supplier::all();
        return $this->view('supplier_list', ['suppliers' => $suppliers, 'drivers' => Supplier::drivers()]);
    }

    public function edit(int $id = 0): Response
    {
        $supplier = $id ? Supplier::find($id) : null;
        if ($id && !$supplier) return $this->error('货源不存在', admin_url('/suppliers'));
        if ($this->request->isPost()) {
            $name = trim((string)$this->request->param('name'));
            $driver = (string)$this->request->param('driver', 'whmcs');
            $apiUrl = rtrim(trim((string)$this->request->param('api_url')), '/');
            if ($name === '') return $this->error('请填写货源名称');
            if (!array_key_exists($driver, Supplier::drivers())) return $this->error('请选择有效的驱动');
            if (!preg_match('#^https?://#i', $apiUrl)) return $this->error('请填写以 http(s):// 开头的接口地址');
            if ($driver === 'whmcs' && (string)$this->request->param('identifier') === '') {
                return $this->error('WHMCS 需要填写 API Identifier');
            }
            if ($driver === 'cube' && trim((string)$this->request->param('api_key')) === '' && !$supplier) {
                return $this->error('魔方 Bridge 需要填写 Key');
            }
            $data = [
                'name' => $name, 'driver' => $driver, 'api_url' => $apiUrl,
                'identifier' => trim((string)$this->request->param('identifier')),
                'currency' => strtoupper(trim((string)$this->request->param('currency', 'CNY'))) ?: 'CNY',
                'markup' => (float)$this->request->param('markup', 20),
                'auto_price' => $this->request->bool('auto_price') ? 1 : 0,
                'auto_sync' => $this->request->bool('auto_sync') ? 1 : 0,
                'status' => $this->request->bool('status') ? 1 : 0,
                'product_group_id' => $this->request->int('product_group_id'),
                'server_group_id' => $this->request->int('server_group_id'),
                'config' => json_encode([
                    'exchange_rate' => (float)$this->request->param('exchange_rate', 0),
                    'timeout' => max(5, $this->request->int('timeout', 30)),
                    'verify_ssl' => $this->request->bool('verify_ssl') ? 1 : 0,
                    'paymentmethod' => (string)$this->request->param('paymentmethod', 'mailin'),
                    'auto_accept' => $this->request->bool('auto_accept') ? 1 : 0,
                    'noinvoice' => $this->request->bool('noinvoice') ? 1 : 0,
                    'noemail' => $this->request->bool('noemail') ? 1 : 0,
                    'module_create' => $this->request->bool('module_create') ? 1 : 0,
                    'renew_mode' => (string)$this->request->param('renew_mode', 'update'),
                    'auto_pay' => $this->request->bool('auto_pay') ? 1 : 0,
                    'sign' => $this->request->bool('sign') ? 1 : 0,
                    'note' => trim((string)$this->request->param('note')),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => now(),
            ];
            $secret = (string)$this->request->param('secret');
            if ($secret !== '' || !$supplier) $data['secret'] = $secret;
            $apiKey = (string)$this->request->param('api_key');
            if ($apiKey !== '' || !$supplier) $data['api_key'] = $apiKey;
            if ($supplier) {
                Db::table('supplier')->where('id', $id)->update($data);
                $this->logAction('编辑货源', ['id' => $id, 'name' => $name]);
            } else {
                $data['created_at'] = now();
                $id = Db::table('supplier')->insert($data);
                $this->logAction('添加货源', ['id' => $id, 'name' => $name]);
            }
            $saved = Supplier::find($id);
            if ($saved) Supplier::ensureInfrastructure($saved);
            return $this->success('货源已保存，可继续拉取产品', admin_url('/supplier/' . $id));
        }
        $groups = Db::table('product_group')->order('sort')->select();
        $serverGroups = Db::table('server_group')->order('id')->select();
        return $this->view('supplier_form', compact('supplier', 'groups', 'serverGroups'));
    }

    public function detail(int $id): Response
    {
        $supplier = Supplier::find($id);
        if (!$supplier) return $this->error('货源不存在', admin_url('/suppliers'));
        $stats = Supplier::stats($id);
        $mappings = Db::table('supplier_product')->where('supplier_id', $id)->order('id', 'desc')->select();
        foreach ($mappings as &$m) {
            $m['product'] = Db::table('product')->where('id', $m['product_id'])->find();
            $m['pricing'] = $m['product'] ? Db::table('pricing')->where('product_id', $m['product_id'])->order('price')->select() : [];
            $m['cost_data'] = json_decode((string)$m['cost'], true) ?: [];
        }
        unset($m);
        $services = Db::table('supplier_service')->where('supplier_id', $id)->order('id', 'desc')->limit(50)->select();
        foreach ($services as &$s) {
            $s['host'] = Db::table('host')->where('id', $s['host_id'])->find();
            $s['user'] = $s['host'] ? Db::table('user')->where('id', $s['host']['user_id'])->find() : null;
        }
        unset($s);
        $logs = Db::table('supplier_log')->where('supplier_id', $id)->order('id', 'desc')->limit(30)->select();
        return $this->view('supplier_detail', compact('supplier', 'stats', 'mappings', 'services', 'logs'));
    }

    /** 预览远端产品 */
    public function remote(int $id): Response
    {
        $supplier = Supplier::find($id);
        if (!$supplier) return $this->error('货源不存在', admin_url('/suppliers'));
        $result = Supplier::remoteProducts($id);
        $groups = Db::table('product_group')->order('sort')->select();
        return $this->view('supplier_remote', compact('supplier', 'result', 'groups'));
    }

    public function pull(int $id): Response
    {
        if (!$this->request->isPost()) return $this->redirect(admin_url('/supplier/' . $id . '/remote'));
        $supplier = Supplier::find($id);
        if (!$supplier) return $this->error('货源不存在');
        $opts = [
            'group_mode' => (string)$this->request->param('group_mode', 'single'),
            'group_id' => $this->request->int('group_id'),
            'markup' => (float)$this->request->param('markup', $supplier['markup']),
            'publish' => $this->request->bool('publish'),
            'create_new' => $this->request->bool('create_new'),
            'update_existing' => $this->request->bool('update_existing'),
            'auto_price' => $this->request->bool('auto_price'),
            'prefix' => (string)$this->request->param('prefix', ''),
            'suffix' => (string)$this->request->param('suffix', ''),
        ];
        $ids = array_values(array_filter((array)$this->request->param('ids', []), fn($v) => $v !== ''));
        if ($ids) {
            $remote = Supplier::remoteProducts($id);
            if (empty($remote['ok'])) return $this->error($remote['error'] ?? '拉取失败');
            $selected = [];
            foreach ((array)($remote['products'] ?? []) as $p) {
                if (in_array((string)$p['remote_id'], array_map('strval', $ids), true)) $selected[] = $p;
            }
            $res = Supplier::importProducts($supplier, $selected, $opts);
        } else {
            $res = Supplier::syncProducts($id, $opts);
        }
        $this->logAction('拉取货源产品', ['supplier_id' => $id, 'result' => $res['msg'] ?? '']);
        return !empty($res['ok'])
            ? $this->success($res['msg'] ?? '同步完成', admin_url('/supplier/' . $id))
            : $this->error($res['error'] ?? '同步失败', admin_url('/supplier/' . $id . '/remote'));
    }

    public function sync(int $id): Response
    {
        if (!$this->request->isPost()) return $this->redirect(admin_url('/supplier/' . $id));
        $res = Supplier::syncServices($id, 200);
        $this->logAction('同步货源服务', ['supplier_id' => $id, 'result' => $res]);
        return !empty($res['ok']) ? $this->success($res['msg'] ?? '同步完成', admin_url('/supplier/' . $id))
            : $this->error($res['error'] ?? '同步失败', admin_url('/supplier/' . $id));
    }

    public function test(int $id): Response
    {
        if (!$this->request->isPost()) return $this->redirect(admin_url('/supplier/' . $id));
        $res = Supplier::test($id);
        $this->logAction('测试货源', ['supplier_id' => $id, 'result' => $res]);
        return !empty($res['ok']) ? $this->success($res['msg'] ?? '连接成功', admin_url('/supplier/' . $id))
            : $this->error($res['error'] ?? '连接失败', admin_url('/supplier/' . $id));
    }

    public function delete(int $id): Response
    {
        if (!$this->request->isPost()) return $this->redirect(admin_url('/suppliers'));
        $supplier = Supplier::find($id);
        if (!$supplier) return $this->error('货源不存在');
        if (Db::table('supplier_service')->where('supplier_id', $id)->exists()) {
            return $this->error('该货源下仍有服务，不能删除；请先处理服务或停用货源');
        }
        Db::transaction(function () use ($id, $supplier) {
            $productIds = Db::table('supplier_product')->where('supplier_id', $id)->column('product_id');
            foreach ($productIds as $pid) {
                if ((int)$pid > 0) {
                    Db::table('product')->where('id', (int)$pid)->update(['status' => 0, 'hidden' => 1, 'module' => 'manual']);
                }
            }
            Db::table('supplier_product')->where('supplier_id', $id)->delete();
            Db::table('supplier_log')->where('supplier_id', $id)->delete();
            Db::table('supplier')->where('id', $id)->delete();
            if ((int)$supplier['server_id'] > 0) {
                Db::table('server')->where('id', (int)$supplier['server_id'])->where('module', 'supplier')->delete();
            }
        });
        $this->logAction('删除货源', ['id' => $id]);
        return $this->success('货源已删除，导入的产品已下架并改为人工开通', admin_url('/suppliers'));
    }
}
