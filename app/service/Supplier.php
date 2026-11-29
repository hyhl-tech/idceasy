<?php
/**
 * 货源 / 上游供应商引擎
 *
 * 核心职责：
 *   1. 把 WHMCS / 魔方财务等上游的产品拉取到本地，按成本 + 加价生成本地售价；
 *   2. 本地售出后到上游下单、开通、续费、暂停、删除、改密；
 *   3. 定期同步上游服务状态与到期时间；
 *   4. 将上游产品映射（supplier_product）与服务映射（supplier_service）持久化。
 */
namespace app\service;

use app\service\supplier\CubeDriver;
use app\service\supplier\Driver;
use app\service\supplier\WhmcsDriver;
use think\Db;
use think\Plugin;

class Supplier
{
    public static function drivers(): array
    {
        return [
            'whmcs' => 'WHMCS（API）',
            'cube' => '魔方财务 / Bridge v1',
        ];
    }

    /** @return array<int, array> */
    public static function all(bool $onlyEnabled = false): array
    {
        $q = Db::table('supplier');
        if ($onlyEnabled) $q->where('status', 1);
        $rows = $q->order('id')->select();
        foreach ($rows as &$row) {
            $row['config'] = json_decode((string)($row['config'] ?? ''), true) ?: [];
            $row['product_count'] = (int)Db::table('supplier_product')->where('supplier_id', $row['id'])->count();
            $row['service_count'] = (int)Db::table('supplier_service')->where('supplier_id', $row['id'])->count();
        }
        unset($row);
        return $rows;
    }

    public static function find(int $id): ?array
    {
        $row = Db::table('supplier')->where('id', $id)->find();
        if (!$row) return null;
        $row['config'] = json_decode((string)($row['config'] ?? ''), true) ?: [];
        return $row;
    }

    public static function driver(array $supplier): Driver
    {
        $driver = (string)($supplier['driver'] ?? 'whmcs');
        $class = match ($driver) {
            'whmcs' => WhmcsDriver::class,
            'cube', 'cubecp' => CubeDriver::class,
            default => throw new \RuntimeException('不支持的货源驱动：' . $driver),
        };
        return new $class($supplier);
    }

    public static function test(int $id): array
    {
        $supplier = self::find($id);
        if (!$supplier) return ['ok' => false, 'error' => '货源不存在'];
        try {
            $res = self::driver($supplier)->test();
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'error' => $e->getMessage()];
        }
        self::log($id, 'test', [], $res, !empty($res['ok']), (string)($res['msg'] ?? $res['error'] ?? ''));
        return $res;
    }

    /**
     * 确保货源拥有本地产品分组、服务器分组和 supplier 服务器节点。
     * supplier 服务器节点携带加密的 supplier:<id>，server/supplier 插件据此找到货源。
     */
    public static function ensureInfrastructure(array $supplier): array
    {
        $id = (int)$supplier['id'];
        if ($id <= 0) return $supplier;
        $base = base_currency();

        $productGroupId = (int)($supplier['product_group_id'] ?? 0);
        if ($productGroupId <= 0 || !Db::table('product_group')->where('id', $productGroupId)->exists()) {
            $productGroupId = Db::table('product_group')->insert([
                'name' => '货源 - ' . $supplier['name'],
                'slug' => 'supplier-' . $id,
                'description' => '由货源「' . $supplier['name'] . '」自动创建的产品分组',
                'sort' => 100, 'hidden' => 1, 'created_at' => now(),
            ]);
        }

        $serverGroupId = (int)($supplier['server_group_id'] ?? 0);
        if ($serverGroupId <= 0 || !Db::table('server_group')->where('id', $serverGroupId)->exists()) {
            $serverGroupId = Db::table('server_group')->insert([
                'name' => '货源 - ' . $supplier['name'], 'created_at' => now(),
            ]);
        }

        $serverId = (int)($supplier['server_id'] ?? 0);
        $server = $serverId > 0 ? Db::table('server')->where('id', $serverId)->find() : null;
        if (!$server || $server['module'] !== 'supplier') {
            $serverId = Db::table('server')->insert([
                'name' => '货源 - ' . $supplier['name'],
                'module' => 'supplier',
                'group_id' => $serverGroupId,
                'host' => (string)$supplier['api_url'],
                'port' => 0,
                'username' => (string)($supplier['identifier'] ?? ''),
                'password' => '',
                'api_key' => encrypt_str('supplier:' . $id),
                'secure' => 1,
                'status' => (int)$supplier['status'] === 1 ? 1 : 0,
                'max_accounts' => 0,
                'notes' => '由「货源 / 上游」自动创建，请勿手工修改 api_key',
                'created_at' => now(),
            ]);
        } else {
            Db::table('server')->where('id', $serverId)->update([
                'name' => '货源 - ' . $supplier['name'],
                'group_id' => $serverGroupId,
                'host' => (string)$supplier['api_url'],
                'username' => (string)($supplier['identifier'] ?? ''),
                'api_key' => encrypt_str('supplier:' . $id),
                'status' => (int)$supplier['status'] === 1 ? 1 : 0,
            ]);
        }

        Db::table('supplier')->where('id', $id)->update([
            'product_group_id' => $productGroupId,
            'server_group_id' => $serverGroupId,
            'server_id' => $serverId,
            'updated_at' => now(),
        ]);
        $supplier['product_group_id'] = $productGroupId;
        $supplier['server_group_id'] = $serverGroupId;
        $supplier['server_id'] = $serverId;
        return $supplier;
    }

    /** 拉取并导入上游产品 */
    public static function syncProducts(int $id, array $opts = []): array
    {
        $supplier = self::find($id);
        if (!$supplier) return ['ok' => false, 'error' => '货源不存在'];
        try {
            $res = self::driver($supplier)->fetchProducts();
        } catch (\Throwable $e) {
            self::log($id, 'pull_products', [], [], false, $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        if (empty($res['ok'])) {
            self::log($id, 'pull_products', [], $res, false, (string)($res['error'] ?? ''));
            return $res;
        }
        $import = self::importProducts($supplier, (array)($res['products'] ?? []), $opts);
        Db::table('supplier')->where('id', $id)->update(['last_sync_at' => now(), 'updated_at' => now()]);
        self::log($id, 'pull_products', $opts, $import, !empty($import['ok']), (string)($import['msg'] ?? ''));
        Plugin::hook('supplier.product.pulled', ['supplier_id' => $id, 'result' => $import]);
        return $import;
    }

    public static function importProducts(array $supplier, array $remoteProducts, array $opts = []): array
    {
        $supplier = self::ensureInfrastructure($supplier);
        $supplierId = (int)$supplier['id'];
        $markup = isset($opts['markup']) && $opts['markup'] !== '' ? (float)$opts['markup'] : (float)$supplier['markup'];
        $autoPrice = array_key_exists('auto_price', $opts) ? (bool)$opts['auto_price'] : (bool)$supplier['auto_price'];
        $createNew = array_key_exists('create_new', $opts) ? (bool)$opts['create_new'] : true;
        $updateExisting = array_key_exists('update_existing', $opts) ? (bool)$opts['update_existing'] : true;
        $publish = array_key_exists('publish', $opts) ? (bool)$opts['publish'] : true;
        $prefix = (string)($opts['prefix'] ?? '');
        $suffix = (string)($opts['suffix'] ?? '');
        $groupMode = (string)($opts['group_mode'] ?? 'single');
        $defaultGroup = (int)($opts['group_id'] ?? $supplier['product_group_id']);
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];

        foreach ($remoteProducts as $remote) {
            try {
                if (!is_array($remote) || (string)($remote['remote_id'] ?? '') === '') { $skipped++; continue; }
                $remoteId = (string)$remote['remote_id'];
                $mapping = self::mappingByRemote($supplierId, $remoteId);
                $localProduct = $mapping && (int)$mapping['product_id'] > 0
                    ? Db::table('product')->where('id', (int)$mapping['product_id'])->find() : null;
                if ($mapping && !$localProduct) {
                    Db::table('supplier_product')->where('id', $mapping['id'])->delete();
                    $mapping = null;
                }
                $name = $prefix . (string)($remote['name'] ?? ('产品 ' . $remoteId)) . $suffix;
                $type = in_array(($remote['type'] ?? 'host'), ['host', 'vps', 'dedicated', 'ssl', 'domain', 'other'], true)
                    ? (string)$remote['type'] : 'host';
                $stock = max(0, (int)($remote['stock'] ?? 0));

                if ($localProduct) {
                    if (!$updateExisting) { $skipped++; continue; }
                    Db::table('product')->where('id', $localProduct['id'])->update([
                        'name' => $name,
                        'description' => (string)($remote['description'] ?? $localProduct['description']),
                        'type' => $type,
                        'module' => 'supplier',
                        'server_group_id' => (int)$supplier['server_group_id'],
                        'stock' => $stock,
                    ]);
                    Db::table('supplier_product')->where('id', $mapping['id'])->update([
                        'remote_data' => json_encode($remote['raw'] ?? $remote, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'cost' => json_encode($remote['pricing'] ?? [], JSON_UNESCAPED_UNICODE),
                        'markup' => $markup, 'auto_price' => $autoPrice ? 1 : 0,
                        'name' => $name, 'status' => 1, 'synced_at' => now(), 'updated_at' => now(),
                    ]);
                    if ($autoPrice) self::writePricing((int)$localProduct['id'], (array)($remote['pricing'] ?? []), $markup, $supplier);
                    $updated++;
                    continue;
                }

                if (!$createNew) { $skipped++; continue; }
                $groupId = $defaultGroup;
                if ($groupMode === 'remote') {
                    $groupName = $prefix . (string)($remote['group'] ?? '默认') . $suffix;
                    $group = Db::table('product_group')->where('name', $groupName)->find();
                    if (!$group) {
                        $groupId = Db::table('product_group')->insert([
                            'name' => $groupName, 'slug' => 'sup-' . $supplierId . '-' . substr(md5($groupName), 0, 8),
                            'description' => '货源「' . $supplier['name'] . '」自动分组', 'sort' => 100, 'hidden' => 0,
                            'created_at' => now(),
                        ]);
                    } else {
                        $groupId = (int)$group['id'];
                    }
                }
                $slug = 'sup' . $supplierId . '-' . preg_replace('/[^a-z0-9\-]/', '', strtolower($remoteId));
                $slug = trim($slug, '-') ?: ('sup' . $supplierId . '-' . random_str(6, 'abcdefghijklmnopqrstuvwxyz0123456789'));
                while (Db::table('product')->where('slug', $slug)->exists()) $slug .= '-' . random_str(3, 'abcdefghijklmnopqrstuvwxyz0123456789');
                $productId = Db::table('product')->insert([
                    'group_id' => $groupId, 'name' => $name, 'slug' => $slug, 'type' => $type,
                    'description' => (string)($remote['description'] ?? ''),
                    'module' => 'supplier', 'server_group_id' => (int)$supplier['server_group_id'],
                    'stock' => $stock, 'auto_setup' => 1, 'require_domain' => 0,
                    'status' => $publish ? 1 : 0, 'hidden' => 0, 'sort' => 0, 'created_at' => now(),
                ]);
                Db::table('supplier_product')->insert([
                    'supplier_id' => $supplierId, 'product_id' => $productId, 'remote_id' => $remoteId,
                    'remote_type' => (string)($remote['type'] ?? 'host'), 'name' => $name,
                    'remote_data' => json_encode($remote['raw'] ?? $remote, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'cost' => json_encode($remote['pricing'] ?? [], JSON_UNESCAPED_UNICODE),
                    'currency' => (string)($supplier['currency'] ?? base_currency()),
                    'markup' => $markup, 'auto_price' => $autoPrice ? 1 : 0, 'status' => 1,
                    'synced_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                self::writePricing($productId, (array)($remote['pricing'] ?? []), $markup, $supplier);
                $created++;
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();
                $skipped++;
            }
        }
        return [
            'ok' => true,
            'msg' => '产品同步完成：新增 ' . $created . '，更新 ' . $updated . '，跳过 ' . $skipped,
            'created' => $created, 'updated' => $updated, 'skipped' => $skipped, 'errors' => $errors,
        ];
    }

    /** 把上游成本价按汇率 + 加价写入本地 pricing（基准货币） */
    protected static function writePricing(int $productId, array $pricing, float $markup, array $supplier): void
    {
        foreach ($pricing as $cycle => $row) {
            if (!in_array($cycle, cycles(), true)) continue;
            $cost = (float)($row['price'] ?? 0);
            $setup = (float)($row['setup_fee'] ?? 0);
            $currency = (string)($row['currency'] ?? $supplier['currency'] ?? base_currency());
            $priceBase = self::costToBase($cost, $currency, $supplier);
            $setupBase = self::costToBase($setup, $currency, $supplier);
            if ($priceBase <= 0 && $setupBase <= 0) continue;
            $price = round($priceBase * (1 + $markup / 100), 2);
            $setupPrice = round($setupBase * (1 + $markup / 100), 2);
            $exists = Db::table('pricing')->where(['product_id' => $productId, 'cycle' => $cycle])->find();
            $data = [
                'price' => $price, 'setup_fee' => $setupPrice,
                'currency' => base_currency(), 'enabled' => 1,
            ];
            if ($exists) Db::table('pricing')->where('id', $exists['id'])->update($data);
            else Db::table('pricing')->insert($data + ['product_id' => $productId]);
        }
    }

    /** 上游成本换算为基准货币；未知货币时使用货源配置的 exchange_rate */
    public static function costToBase(float $amount, string $currency, array $supplier): float
    {
        $currency = strtoupper($currency) ?: base_currency();
        if ($currency === base_currency()) return round($amount, 4);
        $row = Db::table('currency')->where('code', $currency)->find();
        $rate = $row ? (float)$row['rate'] : 0.0;
        if ($rate <= 0) $rate = (float)($supplier['config']['exchange_rate'] ?? 0);
        if ($rate <= 0) return 0.0;
        return round($amount / $rate, 4);
    }

    public static function mapping(int $supplierId, int $localProductId): ?array
    {
        return Db::table('supplier_product')->where(['supplier_id' => $supplierId, 'product_id' => $localProductId])->find();
    }

    public static function mappingByRemote(int $supplierId, string $remoteId): ?array
    {
        return Db::table('supplier_product')->where(['supplier_id' => $supplierId, 'remote_id' => $remoteId])->find();
    }

    public static function remoteProducts(int $id): array
    {
        $supplier = self::find($id);
        if (!$supplier) return ['ok' => false, 'error' => '货源不存在'];
        try {
            $res = self::driver($supplier)->fetchProducts();
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        if (empty($res['ok'])) return $res;
        foreach ((array)($res['products'] ?? []) as &$p) {
            $p['existing'] = self::mappingByRemote($id, (string)($p['remote_id'] ?? ''));
            $p['preview'] = [];
            foreach ((array)($p['pricing'] ?? []) as $cycle => $row) {
                $base = self::costToBase((float)($row['price'] ?? 0), (string)($row['currency'] ?? $supplier['currency']), $supplier);
                $p['preview'][$cycle] = round($base * (1 + (float)$supplier['markup'] / 100), 2);
            }
        }
        unset($p);
        return $res;
    }

    /* ------------------------------------------------------------------
     * 服务履约
     * ------------------------------------------------------------------ */
    public static function provision(int $supplierId, array $params): array
    {
        $supplier = self::find($supplierId);
        if (!$supplier) return ['ok' => false, 'error' => '货源不存在'];
        $hostId = (int)($params['host_id'] ?? 0);
        $localProductId = (int)($params['product_id'] ?? 0);
        $existing = $hostId > 0 ? Db::table('supplier_service')->where(['supplier_id' => $supplierId, 'host_id' => $hostId])->find() : null;
        if ($existing) {
            // 已有上游订单/服务：只同步状态，绝不重复下单
            $sync = self::syncService($hostId);
            $remoteStatus = (string)($sync['status'] ?? $existing['remote_status'] ?? 'pending');
            return [
                'ok' => true,
                'remote_id' => (string)$existing['remote_id'],
                'pending' => !in_array($remoteStatus, ['active', 'suspended'], true),
                'msg' => $remoteStatus === 'active' ? '上游服务已开通' : '上游订单已存在，等待同步',
            ];
        }
        $mapping = self::mapping($supplierId, $localProductId);
        if (!$mapping) return ['ok' => false, 'error' => '该产品尚未绑定上游货源产品，请先在「货源 / 上游」同步产品'];
        $driver = self::driver($supplier);
        try {
            $res = $driver->createService($mapping, $params);
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'error' => $e->getMessage()];
        }
        self::log($supplierId, 'create_service', $params, $res, !empty($res['ok']), (string)($res['msg'] ?? $res['error'] ?? ''));
        if (!empty($res['ok'])) {
            self::recordService($supplierId, $hostId, (string)($res['remote_id'] ?? ''), $res);
            Plugin::hook('supplier.service.created', ['supplier_id' => $supplierId, 'host_id' => $hostId, 'result' => $res]);
        } else {
            Plugin::hook('supplier.error', ['supplier_id' => $supplierId, 'host_id' => $hostId, 'action' => 'create', 'error' => $res['error'] ?? '']);
        }
        return $res;
    }

    public static function recordService(int $supplierId, int $hostId, string $remoteId, array $res = []): int
    {
        $exists = Db::table('supplier_service')->where(['supplier_id' => $supplierId, 'host_id' => $hostId])->find();
        $data = [
            'supplier_id' => $supplierId, 'host_id' => $hostId, 'remote_id' => $remoteId,
            'remote_data' => json_encode($res['remote_data'] ?? $res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'remote_status' => (string)($res['remote_status'] ?? 'active'),
            'last_sync_at' => now(), 'updated_at' => now(),
        ];
        if ($exists) {
            Db::table('supplier_service')->where('id', $exists['id'])->update($data);
            return (int)$exists['id'];
        }
        $data['created_at'] = now();
        return Db::table('supplier_service')->insert($data);
    }

    /** @return array{service:array,supplier:array}|null */
    public static function serviceForHost(int $hostId): ?array
    {
        $service = Db::table('supplier_service')->where('host_id', $hostId)->find();
        if (!$service) return null;
        $supplier = self::find((int)$service['supplier_id']);
        return $supplier ? ['service' => $service, 'supplier' => $supplier] : null;
    }

    public static function serviceAction(int $hostId, string $action, array $extra = []): array
    {
        $ctx = self::serviceForHost($hostId);
        if (!$ctx) return ['ok' => false, 'error' => '该服务未绑定上游货源'];
        try {
            $res = self::driver($ctx['supplier'])->serviceAction($ctx['service'], $action, $extra);
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'error' => $e->getMessage()];
        }
        self::log((int)$ctx['supplier']['id'], 'service_' . $action, ['host_id' => $hostId, 'extra' => $extra], $res,
            !empty($res['ok']), (string)($res['msg'] ?? $res['error'] ?? ''));
        if (!empty($res['ok'])) {
            $statusMap = ['suspend' => 'suspended', 'unsuspend' => 'active', 'terminate' => 'terminated', 'create' => 'active'];
            if (isset($statusMap[$action])) {
                Db::table('supplier_service')->where('id', $ctx['service']['id'])->update([
                    'remote_status' => $statusMap[$action], 'last_sync_at' => now(),
                ]);
            }
        }
        return $res;
    }

    public static function syncService(int $hostId): array
    {
        $ctx = self::serviceForHost($hostId);
        if (!$ctx) return ['ok' => false, 'error' => '该服务未绑定上游货源'];
        try {
            $res = self::driver($ctx['supplier'])->fetchService($ctx['service']);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        if (empty($res['ok'])) return $res;
        return self::applyRemoteService($ctx, (array)($res['data'] ?? []), $hostId);
    }

    public static function syncServices(int $supplierId, int $limit = 100): array
    {
        $supplier = self::find($supplierId);
        if (!$supplier) return ['ok' => false, 'error' => '货源不存在'];
        $services = Db::table('supplier_service')->where('supplier_id', $supplierId)->order('id', 'desc')->limit($limit)->select();
        if (!$services) return ['ok' => true, 'msg' => '没有需要同步的服务', 'synced' => 0];
        try {
            $remote = self::driver($supplier)->fetchServices($services);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        $synced = 0;
        foreach ($services as $service) {
            $remoteId = (string)$service['remote_id'];
            if (!isset($remote[$remoteId])) continue;
            self::applyRemoteService(['service' => $service, 'supplier' => $supplier], (array)$remote[$remoteId], (int)$service['host_id']);
            $synced++;
        }
        Db::table('supplier')->where('id', $supplierId)->update(['last_sync_at' => now(), 'updated_at' => now()]);
        self::log($supplierId, 'sync_services', ['limit' => $limit], ['synced' => $synced], true, '同步 ' . $synced . ' 个服务');
        return ['ok' => true, 'msg' => '已同步 ' . $synced . ' 个服务状态', 'synced' => $synced];
    }

    protected static function applyRemoteService(array $ctx, array $data, int $hostId): array
    {
        $status = strtolower((string)($data['status'] ?? ''));
        $statusMap = [
            'active' => 'active', 'suspended' => 'suspended', 'terminated' => 'terminated',
            'cancelled' => 'cancelled', 'pending' => 'pending', 'fraud' => 'suspended',
        ];
        $localStatus = $statusMap[$status] ?? '';
        $nextDue = (string)($data['nextduedate'] ?? $data['next_due'] ?? $data['expires_at'] ?? '');
        $update = [];
        if ($localStatus !== '') $update['status'] = $localStatus;
        if ($nextDue !== '') $update['next_due'] = date('Y-m-d H:i:s', strtotime($nextDue));
        if (!empty($data['domain']) && empty($data['keep_domain'])) $update['domain'] = (string)$data['domain'];
        if (!empty($data['username'])) $update['username'] = (string)$data['username'];
        if (!empty($data['ip'])) $update['ip'] = (string)$data['ip'];
        if ($update) Db::table('host')->where('id', $hostId)->update($update + ['updated_at' => now()]);
        Db::table('supplier_service')->where('id', (int)$ctx['service']['id'])->update([
            'remote_status' => $status ?: (string)($ctx['service']['remote_status'] ?? ''),
            'remote_data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'expires_at' => $nextDue !== '' ? date('Y-m-d H:i:s', strtotime($nextDue)) : ($ctx['service']['expires_at'] ?? null),
            'last_sync_at' => now(), 'updated_at' => now(),
        ]);
        Plugin::hook('supplier.service.synced', ['supplier_id' => (int)$ctx['supplier']['id'], 'host_id' => $hostId, 'data' => $data]);
        return ['ok' => true, 'msg' => '同步完成', 'status' => $localStatus, 'data' => $data];
    }

    public static function renew(int $hostId, int $months = 1): array
    {
        $ctx = self::serviceForHost($hostId);
        if (!$ctx) return ['ok' => false, 'error' => '该服务未绑定上游货源'];
        try {
            $res = self::driver($ctx['supplier'])->renewService($ctx['service'], max(1, $months));
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'error' => $e->getMessage()];
        }
        self::log((int)$ctx['supplier']['id'], 'renew', ['host_id' => $hostId, 'months' => $months], $res,
            !empty($res['ok']), (string)($res['msg'] ?? $res['error'] ?? ''));
        return $res;
    }

    public static function usage(int $hostId): array
    {
        $ctx = self::serviceForHost($hostId);
        if (!$ctx) return ['ok' => false, 'error' => '该服务未绑定上游货源'];
        try {
            return self::driver($ctx['supplier'])->usage($ctx['service']);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public static function loginUrl(int $hostId): array
    {
        $ctx = self::serviceForHost($hostId);
        if (!$ctx) return ['ok' => false, 'error' => '该服务未绑定上游货源'];
        try {
            return self::driver($ctx['supplier'])->loginUrl($ctx['service']);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public static function log(int $supplierId, string $action, $request, $response, bool $ok, string $message = ''): void
    {
        try {
            Db::table('supplier_log')->insert([
                'supplier_id' => $supplierId, 'action' => $action, 'status' => $ok ? 'success' : 'failed',
                'request' => is_string($request) ? $request : json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'response' => is_string($response) ? $response : json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'message' => mb_substr($message, 0, 250), 'created_at' => now(),
            ]);
        } catch (\Throwable $e) {}
    }

    public static function stats(int $supplierId): array
    {
        return [
            'products' => (int)Db::table('supplier_product')->where('supplier_id', $supplierId)->count(),
            'mapped' => (int)Db::table('supplier_product')->where('supplier_id', $supplierId)->where('product_id', '>', 0)->count(),
            'services' => (int)Db::table('supplier_service')->where('supplier_id', $supplierId)->count(),
            'errors_24h' => (int)Db::table('supplier_log')->where('supplier_id', $supplierId)->where('status', 'failed')
                ->whereRaw('created_at >= ?', [date('Y-m-d H:i:s', time() - 86400)])->count(),
        ];
    }
}
