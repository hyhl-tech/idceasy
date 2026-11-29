<?php
/**
 * 计费核心：购物车结算、账单、支付、开通、续费、催缴、退款、升级
 */
namespace app\service;

use think\Db;

class Billing
{
    /* ---------------------------- 优惠码 ---------------------------- */
    public static function couponCheck(string $code, float $subtotal, ?string $currency = null): array
    {
        $code = strtoupper(trim($code));
        if ($code === '') return ['ok' => false, 'error' => '请输入优惠码'];
        $coupon = Db::table('coupon')->where('code', $code)->where('status', 1)->find();
        if (!$coupon) return ['ok' => false, 'error' => '优惠码不存在或已停用'];
        $now = time();
        if ($coupon['start_at'] && strtotime($coupon['start_at']) > $now) return ['ok' => false, 'error' => '优惠码尚未生效'];
        if ($coupon['end_at'] && strtotime($coupon['end_at']) < $now) return ['ok' => false, 'error' => '优惠码已过期'];
        if ((int)$coupon['max_uses'] > 0 && (int)$coupon['uses'] >= (int)$coupon['max_uses']) {
            return ['ok' => false, 'error' => '优惠码使用次数已满'];
        }
        $currency = $currency ?: display_currency();
        $minTotal = convert_currency((float)$coupon['min_total'], base_currency(), $currency);
        if ($minTotal > 0 && $subtotal < $minTotal) {
            return ['ok' => false, 'error' => '订单满 ' . money($minTotal, $currency) . ' 可用'];
        }
        if ($coupon['type'] === 'percent') {
            $discount = $subtotal * (float)$coupon['value'] / 100;
        } else {
            $discount = convert_currency((float)$coupon['value'], base_currency(), $currency);
        }
        $discount = round(min($discount, $subtotal), 2);
        return ['ok' => true, 'error' => '', 'discount' => $discount, 'coupon' => $coupon];
    }

    /* ---------------------------- 下单 ---------------------------- */
    public static function createOrder(int $userId, array $items, array $opts = []): array
    {
        $user = Db::table('user')->where('id', $userId)->find();
        if (!$user) throw new \RuntimeException('用户不存在');
        if (!$items) throw new \RuntimeException('购物车为空');

        $currency = strtoupper((string)($user['currency'] ?: cfg('currency', 'CNY'))) ?: 'CNY';
        $subtotal = 0.0;
        $prepared = [];

        foreach ($items as $item) {
            $type = $item['type'] ?? 'product';
            $qty = max(1, min(10, (int)($item['qty'] ?? 1)));

            if ($type === 'domain' || $type === 'transfer') {
                $domain = DomainService::normalize((string)($item['domain'] ?? ''));
                if (!DomainService::valid($domain)) {
                    throw new \RuntimeException('域名格式不正确: ' . $domain);
                }
                $tld = DomainService::tldOf($domain);
                $tldRow = Db::table('domain_tld')->where('tld', $tld)->where('status', 1)->find();
                if (!$tldRow) throw new \RuntimeException('暂不支持 .' . $tld . ' 后缀');
                $years = max(1, min(10, $qty));
                $options = [];
                if ($type === 'transfer') {
                    $authCode = trim((string)($item['auth_code'] ?? ''));
                    if (strlen($authCode) < 6) throw new \RuntimeException('请填写正确的域名转移密码（EPP Code）');
                    $rawUnit = (float)($tldRow['transfer_price'] ?: $tldRow['register_price']);
                    $unit = convert_currency($rawUnit, (string)($tldRow['currency'] ?? base_currency()), $currency);
                    $registrar = (string)($tldRow['registrar'] ?: cfg('domain_default_registrar', 'namesilo'));
                    $options = ['auth_code' => $authCode];
                    $name = '.' . $tld . ' 域名转入 ' . $domain;
                } else {
                    $quote = DomainService::priceForOrder($domain, $years, (string)($item['registrar'] ?? ''));
                    if (!$quote['ok']) throw new \RuntimeException($quote['error'] ?? '域名报价失败');
                    $unit = convert_currency((float)$quote['price'], base_currency(), $currency);
                    $registrar = (string)$quote['registrar'];
                    $name = '.' . $tld . ' 域名注册 ' . $domain;
                }
                if ($unit <= 0) throw new \RuntimeException('该域名暂未配置价格');
                $amount = round($unit * $years, 2);
                $prepared[] = [
                    'product_id' => 0, 'domain' => $domain, 'type' => $type,
                    'qty' => $years, 'cycle' => 'annual', 'unit_price' => $unit, 'setup_fee' => 0,
                    'options' => $options, 'option_names' => '', 'amount' => $amount,
                    'name' => $name, 'tld' => $tld, 'registrar' => $registrar,
                ];
            } else {
                $pid = (int)($item['product_id'] ?? 0);
                $product = Db::table('product')->where('id', $pid)->where('status', 1)->find();
                if (!$product) throw new \RuntimeException('产品不存在或已下架');
                if ((int)$product['stock'] > 0 && (int)$product['stock'] < $qty) {
                    throw new \RuntimeException($product['name'] . ' 库存不足');
                }
                if ((int)$product['require_domain'] === 1 && trim((string)($item['domain'] ?? '')) === '') {
                    throw new \RuntimeException($product['name'] . ' 必须填写绑定域名');
                }
                $cycle = in_array($item['cycle'] ?? '', cycles(), true) ? $item['cycle'] : 'monthly';
                $pricing = Db::table('pricing')->where([
                    'product_id' => $pid, 'cycle' => $cycle, 'enabled' => 1,
                ])->find();
                if (!$pricing) throw new \RuntimeException($product['name'] . ' 未配置该计费周期');
                $priceCurrency = (string)($pricing['currency'] ?? base_currency());
                $unit = convert_currency((float)$pricing['price'], $priceCurrency, $currency);
                $setup = convert_currency((float)$pricing['setup_fee'], $priceCurrency, $currency);

                $optionIds = array_values(array_unique(array_map('intval', (array)($item['options'] ?? []))));
                $optionAmount = 0.0;
                $optionNames = [];
                if ($optionIds) {
                    $values = Db::table('product_option_value')->whereIn('id', $optionIds)->select();
                    $valid = Db::table('product_option')->whereIn('id', array_column($values, 'option_id'))
                        ->where('product_id', $pid)->column('id');
                    foreach ($values as $v) {
                        if (!in_array((int)$v['option_id'], array_map('intval', $valid), true)) continue;
                        $optionAmount += convert_currency((float)$v['price'], base_currency(), $currency);
                        $optionNames[] = $v['name'];
                    }
                }
                $amount = round(($unit + $setup + $optionAmount) * $qty, 2);
                $prepared[] = [
                    'product_id' => $pid, 'domain' => trim((string)($item['domain'] ?? '')), 'type' => $product['type'],
                    'qty' => $qty, 'cycle' => $cycle, 'unit_price' => $unit, 'setup_fee' => $setup,
                    'options' => $optionIds, 'option_names' => implode(' / ', $optionNames), 'amount' => $amount,
                    'name' => $product['name'] . ' (' . cycle_text($cycle) . ')',
                ];
            }
            $subtotal += $amount;
        }
        $subtotal = round($subtotal, 2);

        $discount = 0.0;
        $couponId = 0;
        if (!empty($opts['coupon'])) {
            $check = self::couponCheck((string)$opts['coupon'], $subtotal, $currency);
            if (!$check['ok']) throw new \RuntimeException($check['error']);
            $discount = $check['discount'];
            $couponId = (int)$check['coupon']['id'];
        }

        $tax = 0.0;
        if ((string)cfg('tax_enabled', '0') === '1') {
            $rule = Db::table('tax_rule')->where('status', 1)
                ->whereRaw("(country = ? OR country = '')", [$user['country']])
                ->order('priority')->find();
            if ($rule) $tax = round(($subtotal - $discount) * (float)$rule['rate'] / 100, 2);
        }
        $total = round(max(0, $subtotal - $discount + $tax), 2);
        $orderNo = order_no();

        $orderId = Db::transaction(function () use ($userId, $orderNo, $subtotal, $discount, $tax, $total, $currency, $couponId, $opts, $prepared, $user) {
            $orderId = Db::table('order')->insert([
                'order_no' => $orderNo, 'user_id' => $userId, 'status' => 'pending',
                'total' => $total, 'discount' => $discount, 'tax' => $tax, 'credit' => 0,
                'paid_amount' => 0, 'currency' => $currency, 'coupon_id' => $couponId,
                'note' => (string)($opts['note'] ?? ''), 'ip' => client_ip(), 'created_at' => now(),
            ]);
            foreach ($prepared as $p) {
                Db::table('order_item')->insert([
                    'order_id' => $orderId, 'product_id' => $p['product_id'], 'domain' => $p['domain'],
                    'type' => $p['type'], 'qty' => $p['qty'], 'cycle' => $p['cycle'],
                    'unit_price' => $p['unit_price'], 'setup_fee' => $p['setup_fee'],
                    'options' => json_encode($p['options'], JSON_UNESCAPED_UNICODE),
                    'amount' => $p['amount'], 'status' => 'pending', 'host_id' => 0, 'domain_id' => 0,
                ]);
            }
            if ($couponId) Db::table('coupon')->where('id', $couponId)->increment('uses');
            return $orderId;
        });

        $lines = [];
        foreach ($prepared as $p) {
            $desc = $p['name'] . ($p['option_names'] !== '' ? ' [' . $p['option_names'] . ']' : '')
                . ($p['domain'] !== '' && $p['type'] !== 'domain' ? ' - ' . $p['domain'] : '');
            $lines[] = ['description' => $desc, 'amount' => $p['amount'], 'qty' => 1];
        }
        $invoice = self::createInvoice($userId, $lines, [
            'order_id' => $orderId, 'discount' => $discount, 'tax' => $tax,
            'note' => '订单 ' . $orderNo, 'send_mail' => true,
        ]);

        hook('order.created', ['order_id' => $orderId, 'order_no' => $orderNo, 'user_id' => $userId]);
        try {
            notify_event('order.created', ['order_id' => $orderId, 'order_no' => $orderNo, 'user_id' => $userId], [
                'title' => '新订单 ' . $orderNo,
                'content' => '客户 #' . $userId . ' 下单，金额 ' . money($total, $currency),
                'url' => abs_url('/admin/order/' . $orderId),
                'admin' => true,
                'user' => $user,
            ]);
        } catch (\Throwable $e) {}
        if ($total <= 0.01) {
            self::markPaid($invoice['id'], 'free', 'FREE' . $orderNo, 0, 0, '0 元订单自动支付');
        }
        return [
            'ok' => true, 'order_id' => $orderId, 'order_no' => $orderNo,
            'invoice_id' => $invoice['id'], 'invoice_no' => $invoice['invoice_no'],
            'subtotal' => $subtotal, 'discount' => $discount, 'tax' => $tax, 'total' => $total,
            'currency' => $currency,
        ];
    }

    /* ---------------------------- 余额充值 ---------------------------- */
    public static function createTopup(int $userId, float $amount): array
    {
        $amount = round($amount, 2);
        if ($amount < 1) throw new \RuntimeException('充值金额至少 1 元');
        if ($amount > 100000) throw new \RuntimeException('单次充值不能超过 100000 元');
        $invoice = self::createInvoice($userId, [
            ['description' => '账户余额充值', 'amount' => $amount, 'qty' => 1],
        ], ['note' => '[TOPUP] 账户余额充值', 'send_mail' => true]);
        return ['ok' => true, 'invoice_id' => $invoice['id'], 'invoice_no' => $invoice['invoice_no'], 'amount' => $amount];
    }

    /* ---------------------------- 账单 ---------------------------- */
    public static function createInvoice(int $userId, array $lines, array $opts = []): array
    {
        $user = Db::table('user')->where('id', $userId)->find();
        if (!$user) throw new \RuntimeException('用户不存在');
        $subtotal = 0.0;
        foreach ($lines as $line) $subtotal += (float)$line['amount'] * (int)($line['qty'] ?? 1);
        $subtotal = round($subtotal, 2);
        $discount = round((float)($opts['discount'] ?? 0), 2);
        $tax = round((float)($opts['tax'] ?? 0), 2);
        $total = round(max(0, $subtotal - $discount + $tax), 2);
        $days = (int)($opts['due_days'] ?? cfg('invoice_due_days', 7));
        $no = invoice_no();
        $currency = $opts['currency'] ?? ($user['currency'] ?: cfg('currency', 'CNY'));

        $invoiceId = Db::transaction(function () use ($no, $userId, $opts, $subtotal, $discount, $tax, $total, $days, $currency, $lines) {
            $id = Db::table('invoice')->insert([
                'invoice_no' => $no, 'user_id' => $userId, 'order_id' => (int)($opts['order_id'] ?? 0),
                'status' => 'unpaid', 'subtotal' => $subtotal, 'discount' => $discount, 'tax' => $tax,
                'total' => $total, 'paid' => 0, 'currency' => $currency,
                'due_at' => date('Y-m-d H:i:s', strtotime('+' . max(0, $days) . ' days')),
                'note' => (string)($opts['note'] ?? ''), 'created_at' => now(),
            ]);
            foreach ($lines as $line) {
                Db::table('invoice_item')->insert([
                    'invoice_id' => $id, 'description' => (string)$line['description'],
                    'amount' => (float)$line['amount'], 'qty' => (int)($line['qty'] ?? 1),
                ]);
            }
            return $id;
        });

        $invoice = Db::table('invoice')->where('id', $invoiceId)->find();
        hook('invoice.created', $invoice);
        if (($opts['send_mail'] ?? false) && $user['email']) {
            Mailer::sendTemplate('invoice_created', $user['email'], [
                'name' => $user['name'] ?: $user['email'], 'invoice_no' => $no,
                'total' => money($total, $currency), 'due_at' => $invoice['due_at'],
                'url' => abs_url('/invoice/' . $invoiceId),
            ]);
        }
        return ['id' => $invoiceId, 'invoice_no' => $no, 'total' => $total, 'subtotal' => $subtotal];
    }

    /* ---------------------------- 支付 ---------------------------- */
    public static function markPaid(int $invoiceId, string $gateway, string $tradeNo, float $amount, float $fee = 0.0, string $remark = ''): array
    {
        $paidNow = false;
        $orderId = 0;
        $overpay = 0.0;
        $result = Db::transaction(function () use ($invoiceId, $gateway, $tradeNo, $amount, $fee, $remark, &$paidNow, &$orderId, &$overpay) {
            $invoice = Db::first('SELECT * FROM ' . Db::prefix() . 'invoice WHERE id = ? FOR UPDATE', [$invoiceId]);
            if (!$invoice) return ['ok' => false, 'error' => '账单不存在'];
            if ($invoice['status'] === 'paid') return ['ok' => true, 'paid' => false, 'msg' => '账单已支付', 'invoice' => $invoice];
            if ($tradeNo !== '' && Db::table('transaction')->where('trade_no', $tradeNo)->exists()) {
                return ['ok' => true, 'paid' => false, 'msg' => '重复回调已忽略', 'invoice' => $invoice];
            }
            $amount = round($amount, 2);
            $total = round((float)$invoice['total'], 2);
            $paidBefore = round((float)$invoice['paid'], 2);
            $due = round(max(0, $total - $paidBefore), 2);
            if ($total > 0 && $amount <= 0) return ['ok' => false, 'error' => '支付金额必须大于 0'];
            $applied = min($amount, $due);
            $extra = round(max(0, $amount - $due), 2);
            if ($gateway === 'balance' && $amount > 0) {
                $payer = Db::first('SELECT * FROM ' . Db::prefix() . 'user WHERE id = ? FOR UPDATE', [$invoice['user_id']]);
                if (!$payer || (float)$payer['balance'] + 0.001 < $amount) {
                    return ['ok' => false, 'error' => '账户余额不足'];
                }
                Db::table('user')->where('id', $invoice['user_id'])->decrement('balance', $amount);
            }
            Db::table('transaction')->insert([
                'user_id' => $invoice['user_id'], 'invoice_id' => $invoiceId, 'gateway' => $gateway,
                'trade_no' => $tradeNo ?: ('T' . date('YmdHis') . random_int(1000, 9999)),
                'amount' => $amount, 'fee' => $fee, 'currency' => $invoice['currency'],
                'status' => 'success', 'remark' => $remark, 'created_at' => now(),
            ]);
            $paid = round($paidBefore + $applied, 2);
            $isPaid = $paid + 0.001 >= $total;
            Db::table('invoice')->where('id', $invoiceId)->update([
                'paid' => $isPaid ? $total : $paid, 'status' => $isPaid ? 'paid' : 'unpaid',
                'paid_at' => $isPaid ? now() : null,
            ]);
            if ($extra > 0) {
                // 超额支付自动转入余额，避免客户多付的钱丢失
                Db::table('user')->where('id', $invoice['user_id'])->increment('balance', $extra);
                Db::table('transaction')->insert([
                    'user_id' => $invoice['user_id'], 'invoice_id' => 0, 'gateway' => 'overpay',
                    'trade_no' => 'OVP' . $invoiceId . '-' . date('YmdHis') . random_int(100, 999),
                    'amount' => $extra, 'fee' => 0, 'currency' => $invoice['currency'],
                    'status' => 'success', 'remark' => '超额支付转入余额', 'created_at' => now(),
                ]);
                $overpay = $extra;
            }
            $orderId = (int)$invoice['order_id'];
            if ($isPaid && $orderId) {
                Db::table('order')->where('id', $orderId)->update([
                    'status' => 'paid', 'paid_amount' => $total, 'paid_at' => now(),
                ]);
            }
            $paidNow = $isPaid;
            return ['ok' => true, 'paid' => $isPaid, 'invoice' => $invoice, 'order_id' => $orderId, 'overpay' => $extra];
        });

        if (!$result['ok']) return $result;

        if ($paidNow) {
            $invoice = $result['invoice'];
            $user = Db::table('user')->where('id', $invoice['user_id'])->find();
            if ($orderId) $orderId = (int)$orderId;
            if ($result['order_id'] ?? 0) $orderId = (int)$result['order_id'];
            $isTopup = str_starts_with((string)($invoice['note'] ?? ''), '[TOPUP]');
            if ($isTopup) {
                Db::table('user')->where('id', $invoice['user_id'])->increment('balance', (float)$invoice['total']);
                hook('balance.changed', ['user_id' => (int)$invoice['user_id'], 'amount' => (float)$invoice['total'], 'remark' => '在线充值']);
            } elseif ($orderId) {
                try {
                    self::affiliateCommission($orderId);
                } catch (\Throwable $e) {
                    log_write('billing', '佣金结算失败 #' . $orderId . ': ' . $e->getMessage());
                }
                hook('order.paid', ['order_id' => $orderId, 'invoice_id' => $invoiceId]);
                try {
                    self::activateOrder($orderId);
                } catch (\Throwable $e) {
                    log_write('billing', '订单开通失败 #' . $orderId . ': ' . $e->getMessage());
                }
            }
            if ($overpay > 0) {
                hook('balance.changed', ['user_id' => (int)$invoice['user_id'], 'amount' => $overpay, 'remark' => '超额支付转入余额']);
            }
            hook('invoice.paid', ['invoice_id' => $invoiceId, 'amount' => $amount, 'gateway' => $gateway]);
            try {
                notify_event('invoice.paid', ['invoice_id' => $invoiceId, 'amount' => $amount, 'gateway' => $gateway], [
                    'title' => '账单已支付 ' . $invoice['invoice_no'],
                    'content' => '金额 ' . money($amount, $invoice['currency']) . '，渠道 ' . $gateway,
                    'url' => abs_url('/admin/invoice/' . $invoiceId),
                    'admin' => true,
                    'user' => $user,
                ]);
            } catch (\Throwable $e) {}
            if ($user) {
                try {
                    Mailer::sendTemplate('payment_received', $user['email'], [
                        'name' => $user['name'] ?: $user['email'],
                        'invoice_no' => $invoice['invoice_no'], 'total' => money($amount, $invoice['currency']),
                    ]);
                } catch (\Throwable $e) {
                    log_write('mail', '付款通知入队失败: ' . $e->getMessage());
                }
            }
        }
        return ['ok' => true, 'paid' => $paidNow, 'msg' => $paidNow ? '支付成功' : '已记录付款', 'overpay' => $overpay];
    }

    public static function payWithBalance(int $invoiceId, int $userId): array
    {
        $invoice = Db::table('invoice')->where('id', $invoiceId)->where('user_id', $userId)->find();
        if (!$invoice) return ['ok' => false, 'error' => '账单不存在'];
        if ($invoice['status'] === 'paid') return ['ok' => false, 'error' => '账单已支付'];
        if (str_starts_with((string)($invoice['note'] ?? ''), '[TOPUP]')) return ['ok' => false, 'error' => '充值账单不能使用余额支付'];
        $due = round((float)$invoice['total'] - (float)$invoice['paid'], 2);
        return self::markPaid($invoiceId, 'balance', 'BAL' . $invoiceId . '-' . str_replace('.', '', microtime(true)), $due, 0, '余额支付');
    }

    /* ---------------------------- 开通 / 续费 ---------------------------- */
    public static function activateOrder(int $orderId): void
    {
        $order = Db::table('order')->where('id', $orderId)->find();
        if (!$order) return;
        if ($order['status'] === 'completed') return;
        $user = Db::table('user')->where('id', $order['user_id'])->find();
        $items = Db::table('order_item')->where('order_id', $orderId)->select();
        $anyProcessed = false;

        foreach ($items as $item) {
            if (in_array((string)($item['status'] ?? ''), ['active', 'completed', 'terminated'], true)) continue;
            try {
                if ($item['type'] === 'renewal') {
                    $ok = true;
                    $error = '';
                    if ((int)$item['host_id'] > 0) {
                        $ok = self::renewHost((int)$item['host_id'], $item['cycle']);
                        if (!$ok) $error = '上游或本地续费失败';
                    }
                    if ($ok && (int)$item['domain_id'] > 0) {
                        $res = DomainService::renew((int)$item['domain_id'], max(1, (int)$item['qty']));
                        if (empty($res['ok'])) { $ok = false; $error = (string)($res['error'] ?? '域名续费失败'); }
                    }
                    self::markItem($item, $ok ? 'active' : 'failed');
                    $anyProcessed = true;
                    if (!$ok) log_write('billing', '续费失败 #' . $item['id'] . ': ' . $error);
                    continue;
                }
                if ($item['type'] === 'upgrade' && (int)$item['host_id'] > 0) {
                    self::applyUpgrade((int)$item['host_id'], (int)$item['product_id'], $item['cycle']);
                    self::markItem($item, 'active');
                    $anyProcessed = true;
                    continue;
                }
                if ((int)$item['domain_id'] > 0) {
                    self::markItem($item, 'active');
                    continue;
                }

                if ($item['type'] === 'domain' || $item['type'] === 'transfer' || ($item['product_id'] && self::productType((int)$item['product_id']) === 'domain')) {
                    $domainId = self::createDomainRecord($item, $user, $order);
                    Db::table('order_item')->where('id', $item['id'])->update(['domain_id' => $domainId]);
                    if ($item['type'] === 'transfer') {
                        $opts = json_decode((string)$item['options'], true) ?: [];
                        $res = DomainService::transfer($domainId, (string)($opts['auth_code'] ?? ''));
                    } else {
                        $res = DomainService::register($domainId);
                    }
                    if (empty($res['ok'])) {
                        log_write('domain', '域名履约失败 ' . $item['domain'] . ': ' . ($res['error'] ?? ''));
                        hook('domain.register_failed', ['domain_id' => $domainId, 'error' => $res['error'] ?? '']);
                        self::markItem($item, 'failed');
                    } else {
                        self::markItem($item, 'active');
                    }
                    $anyProcessed = true;
                } else {
                    $hostId = (int)($item['host_id'] ?? 0);
                    $targets = [];
                    if ($hostId > 0 && Db::table('host')->where('id', $hostId)->exists()) {
                        $targets[] = $hostId;
                    } else {
                        $qty = max(1, min(10, (int)($item['qty'] ?? 1)));
                        for ($i = 0; $i < $qty; $i++) {
                            $hid = self::createHostRecord($item, $user, $order);
                            $targets[] = $hid;
                            if ($i === 0) Db::table('order_item')->where('id', $item['id'])->update(['host_id' => $hid]);
                        }
                    }
                    $product = Db::table('product')->where('id', $item['product_id'])->find();
                    $autoSetup = $product ? (int)$product['auto_setup'] === 1 : true;
                    $states = [];
                    foreach ($targets as $hid) {
                        $existingHost = Db::table('host')->where('id', $hid)->find();
                        if ($existingHost && $existingHost['status'] === 'active') {
                            $states[] = 'active';
                            continue;
                        }
                        if (!$autoSetup) {
                            hook('host.manual_setup', ['host_id' => $hid, 'product_id' => (int)$item['product_id']]);
                            $states[] = 'pending';
                            continue;
                        }
                        $res = Provision::create($hid);
                        if (empty($res['ok'])) {
                            log_write('provision', '开通失败 host#' . $hid . ': ' . ($res['error'] ?? ''));
                            hook('host.create_failed', ['host_id' => $hid, 'error' => $res['error'] ?? '']);
                            $states[] = 'failed';
                        } elseif (!empty($res['manual'])) {
                            $states[] = 'pending';
                        } else {
                            $states[] = empty($res['pending']) ? 'active' : 'pending';
                        }
                    }
                    $state = in_array('failed', $states, true) ? 'failed'
                        : (in_array('pending', $states, true) ? 'pending' : 'active');
                    self::markItem($item, $state);
                    $anyProcessed = true;
                }
            } catch (\Throwable $e) {
                self::markItem($item, 'failed');
                log_write('billing', '订单项处理失败 #' . $item['id'] . ': ' . $e->getMessage());
            }
        }

        $pending = Db::table('order_item')->where('order_id', $orderId)->whereIn('status', ['pending', 'failed'])->count();
        Db::table('order')->where('id', $orderId)->update([
            'status' => $pending > 0 ? 'processing' : 'active',
        ]);
        hook('order.activated', ['order_id' => $orderId, 'user_id' => $order['user_id'], 'pending' => $pending]);
        try {
            notify_event('order.activated', ['order_id' => $orderId, 'user_id' => $order['user_id'], 'pending' => $pending], [
                'title' => '订单已开通 ' . $order['order_no'],
                'content' => $pending > 0 ? '仍有 ' . $pending . ' 个项目待处理，请到后台检查' : '所有项目已处理完成',
                'url' => abs_url('/admin/order/' . $orderId),
                'admin' => true,
            ]);
        } catch (\Throwable $e) {}
        if ($user) {
            Mailer::sendTemplate('order_paid', $user['email'], [
                'name' => $user['name'] ?: $user['email'], 'order_no' => $order['order_no'],
                'total' => money($order['total'], $order['currency']), 'url' => abs_url('/order/' . $orderId),
            ]);
        }
    }

    protected static function markItem(array $item, string $status): void
    {
        Db::table('order_item')->where('id', $item['id'])->update(['status' => $status]);
        hook('order.item.' . $status, ['item_id' => (int)$item['id'], 'order_id' => (int)$item['order_id']]);
    }

    protected static function productType(int $productId): string
    {
        static $cache = [];
        if (!isset($cache[$productId])) {
            $cache[$productId] = (string)Db::table('product')->where('id', $productId)->value('type', 'host');
        }
        return $cache[$productId];
    }

    protected static function createHostRecord(array $item, ?array $user, array $order): int
    {
        $product = Db::table('product')->where('id', $item['product_id'])->find();
        if (!$product) throw new \RuntimeException('产品不存在');
        $domain = $item['domain'] ?: ('service-' . $item['id'] . '.' . parse_url(abs_url('/'), PHP_URL_HOST));
        $username = Provision::makeUsername($domain);
        $password = generate_password(14);
        $hostId = Db::table('host')->insert([
            'user_id' => $order['user_id'], 'order_id' => $order['id'], 'product_id' => $product['id'],
            'server_id' => 0, 'domain' => $domain, 'username' => $username,
            'password' => encrypt_str($password), 'status' => 'pending',
            'module' => $product['module'] ?: 'manual', 'cycle' => $item['cycle'] ?: 'monthly',
            'next_due' => next_due($item['cycle'] ?: 'monthly'), 'auto_renew' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ((int)$product['stock'] > 0) {
            Db::table('product')->where('id', $product['id'])->whereRaw('stock > 0')->decrement('stock');
        }
        hook('host.created', ['host_id' => $hostId, 'product_id' => $product['id']]);
        return $hostId;
    }

    protected static function createDomainRecord(array $item, ?array $user, array $order): int
    {
        $domain = strtolower($item['domain']);
        $exists = Db::table('domain')->where('domain', $domain)->find();
        if ($exists) {
            if ((int)$exists['user_id'] !== (int)$order['user_id']) {
                throw new \RuntimeException('域名 ' . $domain . ' 已被其他账户占用');
            }
            return (int)$exists['id'];
        }
        $tld = DomainService::tldOf($domain);
        $years = max(1, (int)$item['qty']);
        $expire = date('Y-m-d H:i:s', strtotime('+' . $years . ' years'));
        $opts = json_decode((string)($item['options'] ?? ''), true) ?: [];
        $authCode = (string)($opts['auth_code'] ?? '');
        $registrar = (string)($item['type'] === 'transfer'
            ? Db::table('domain_tld')->where('tld', $tld)->value('registrar', '')
            : '');
        if ($registrar === '') $registrar = DomainService::chooseRegistrar($domain);
        return Db::table('domain')->insert([
            'user_id' => $order['user_id'], 'order_id' => $order['id'], 'domain' => $domain, 'tld' => $tld,
            'registrar' => $registrar,
            'registrar_domain_id' => '', 'status' => $item['type'] === 'transfer' ? 'transferring' : 'pending',
            'reg_date' => now(), 'expire_date' => $expire, 'next_due' => $expire,
            'auto_renew' => 1, 'lock' => 1, 'privacy' => 0, 'auth_code' => $authCode,
            'ns' => json_encode([], JSON_UNESCAPED_UNICODE), 'dns' => json_encode([], JSON_UNESCAPED_UNICODE),
            'cycle' => 'annual', 'price' => $item['unit_price'], 'currency' => $order['currency'],
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public static function renewHost(int $hostId, string $cycle): bool
    {
        $host = Db::table('host')->where('id', $hostId)->find();
        if (!$host) return false;
        if ($host['status'] === 'terminated') return false;
        $months = cycle_months($cycle ?: $host['cycle']);
        $months = max(1, $months);
        $upstreamExpire = '';
        if (($host['module'] ?: 'manual') !== 'manual') {
            $res = Provision::renew($hostId, $months);
            if (empty($res['ok'])) {
                log_write('billing', '上游续费失败 host#' . $hostId . ': ' . ($res['error'] ?? '未知错误'));
                hook('host.renew_failed', ['host_id' => $hostId, 'error' => $res['error'] ?? '']);
                return false;
            }
            $upstreamExpire = (string)($res['expire_date'] ?? '');
        }
        $base = max(time(), strtotime($host['next_due'] ?: 'now'));
        $newDue = $upstreamExpire !== '' ? date('Y-m-d H:i:s', strtotime($upstreamExpire))
            : date('Y-m-d H:i:s', strtotime('+' . $months . ' months', $base));
        Db::table('host')->where('id', $hostId)->update([
            'next_due' => $newDue, 'cycle' => $cycle ?: $host['cycle'],
            'auto_renew' => 1, 'updated_at' => now(),
        ]);
        if ($host['status'] === 'suspended') {
            $res = Provision::unsuspend($hostId);
            if (!empty($res['ok'])) Db::table('host')->where('id', $hostId)->update(['status' => 'active']);
        }
        hook('host.renewed', ['host_id' => $hostId, 'next_due' => $newDue]);
        return true;
    }

    public static function applyUpgrade(int $hostId, int $productId, string $cycle): void
    {
        $host = Db::table('host')->where('id', $hostId)->find();
        $product = Db::table('product')->where('id', $productId)->find();
        if (!$host || !$product) return;
        $months = cycle_months($cycle);
        Db::table('host')->where('id', $hostId)->update([
            'product_id' => $productId, 'cycle' => $cycle,
            'next_due' => date('Y-m-d H:i:s', strtotime('+' . max(1, $months) . ' months')),
            'updated_at' => now(),
        ]);
        Provision::changePackage($hostId);
        hook('host.upgraded', ['host_id' => $hostId, 'product_id' => $productId, 'cycle' => $cycle]);
    }

    /* ---------------------------- 升级报价 ---------------------------- */
    public static function quoteUpgrade(int $hostId, int $newProductId, string $newCycle): array
    {
        $host = Db::table('host')->where('id', $hostId)->find();
        if (!$host) return ['ok' => false, 'error' => '服务不存在'];
        $product = Db::table('product')->where('id', $newProductId)->where('status', 1)->find();
        if (!$product) return ['ok' => false, 'error' => '目标产品不可用'];
        $user = Db::table('user')->where('id', $host['user_id'])->find();
        $currency = strtoupper((string)($user['currency'] ?? base_currency())) ?: base_currency();
        $oldPrice = product_price((int)$host['product_id'], $host['cycle'], $currency);
        $oldCycleDays = max(1, cycle_months($host['cycle']) * 30);
        $remainDays = max(0, (strtotime($host['next_due']) - time()) / 86400);
        $credit = round((float)$oldPrice['price'] * min(1, $remainDays / $oldCycleDays), 2);
        $newPrice = product_price($newProductId, $newCycle, $currency);
        $payable = round(max(0, (float)$newPrice['price'] - $credit), 2);
        return ['ok' => true, 'credit' => $credit, 'new_price' => (float)$newPrice['price'],
            'payable' => $payable, 'product' => $product, 'currency' => $currency];
    }

    /* ---------------------------- 续费账单生成 ---------------------------- */
    public static function generateRenewals(int $days = 14): array
    {
        $deadline = date('Y-m-d H:i:s', strtotime('+' . $days . ' days'));
        $created = 0;
        $hosts = Db::table('host')->whereIn('status', ['active', 'suspended'])
            ->whereRaw('next_due IS NOT NULL AND next_due <= ?', [$deadline])->limit(200)->select();
        foreach ($hosts as $host) {
            try {
            if (isset($host['auto_renew']) && (int)$host['auto_renew'] === 0) continue;
            if (self::hasUnpaidRenewal('host_id', (int)$host['id'])) continue;
            $product = Db::table('product')->where('id', $host['product_id'])->find();
            if (!$product) continue;
            $user = Db::table('user')->where('id', $host['user_id'])->find();
            $currency = strtoupper((string)($user['currency'] ?? base_currency())) ?: base_currency();
            $price = product_price((int)$host['product_id'], $host['cycle'], $currency);
            if ($price['price'] <= 0) continue;
            self::createRenewalOrder($host['user_id'], [
                'product_id' => $host['product_id'], 'type' => 'renewal', 'domain' => $host['domain'],
                'qty' => 1, 'cycle' => $host['cycle'], 'unit_price' => $price['price'],
                'setup_fee' => 0, 'amount' => $price['price'], 'host_id' => $host['id'], 'domain_id' => 0,
                'name' => $product['name'] . ' 续费',
            ], $currency);
            $created++;
            } catch (\Throwable $e) {
                log_write('billing', '生成主机续费账单失败 #' . $host['id'] . ': ' . $e->getMessage());
            }
        }

        $domains = Db::table('domain')->where('status', 'active')->where('auto_renew', 1)
            ->whereRaw('next_due IS NOT NULL AND next_due <= ?', [$deadline])->limit(200)->select();
        foreach ($domains as $domain) {
            try {
            if (self::hasUnpaidRenewal('domain_id', (int)$domain['id'])) continue;
            $tld = Db::table('domain_tld')->where('tld', $domain['tld'])->find();
            $user = Db::table('user')->where('id', $domain['user_id'])->find();
            $currency = strtoupper((string)($user['currency'] ?? base_currency())) ?: base_currency();
            $raw = (float)($tld['renew_price'] ?? $domain['price']);
            $price = convert_currency($raw, (string)($tld['currency'] ?? base_currency()), $currency);
            if ($price <= 0) continue;
            self::createRenewalOrder($domain['user_id'], [
                'product_id' => 0, 'type' => 'renewal', 'domain' => $domain['domain'], 'qty' => 1,
                'cycle' => 'annual', 'unit_price' => $price, 'setup_fee' => 0, 'amount' => $price,
                'host_id' => 0, 'domain_id' => $domain['id'], 'name' => '域名续费 ' . $domain['domain'],
            ], $currency);
            $created++;
            } catch (\Throwable $e) {
                log_write('billing', '生成域名续费账单失败 #' . $domain['id'] . ': ' . $e->getMessage());
            }
        }
        return ['created' => $created];
    }

    protected static function hasUnpaidRenewal(string $field, int $id): bool
    {
        if (!in_array($field, ['host_id', 'domain_id'], true)) return false;
        $sql = 'SELECT COUNT(*) AS c FROM ' . Db::prefix() . 'invoice i'
            . ' JOIN ' . Db::prefix() . 'order o ON o.id = i.order_id'
            . ' JOIN ' . Db::prefix() . 'order_item oi ON oi.order_id = o.id'
            . " WHERE i.status = 'unpaid' AND oi.{$field} = ? AND oi.type = 'renewal'";
        $row = Db::first($sql, [$id]);
        return ((int)($row['c'] ?? 0)) > 0;
    }

    protected static function createRenewalOrder(int $userId, array $item, string $currency): int
    {
        $orderNo = order_no();
        $total = round((float)$item['amount'], 2);
        $orderId = Db::table('order')->insert([
            'order_no' => $orderNo, 'user_id' => $userId, 'status' => 'pending', 'total' => $total,
            'discount' => 0, 'tax' => 0, 'credit' => 0, 'paid_amount' => 0, 'currency' => $currency,
            'coupon_id' => 0, 'note' => '自动续费', 'ip' => client_ip(), 'created_at' => now(),
        ]);
        Db::table('order_item')->insert([
            'order_id' => $orderId, 'product_id' => $item['product_id'], 'domain' => $item['domain'],
            'type' => 'renewal', 'qty' => $item['qty'], 'cycle' => $item['cycle'],
            'unit_price' => $item['unit_price'], 'setup_fee' => 0, 'options' => '[]', 'amount' => $item['amount'],
            'status' => 'pending', 'host_id' => $item['host_id'], 'domain_id' => $item['domain_id'],
        ]);
        self::createInvoice($userId, [['description' => $item['name'], 'amount' => $item['amount'], 'qty' => 1]], [
            'order_id' => $orderId, 'note' => '自动续费账单 ' . $orderNo, 'send_mail' => true,
        ]);
        return $orderId;
    }

    /* ---------------------------- 用户主动续费 / 升级 ---------------------------- */
    public static function createServiceRenewal(string $type, int $id, int $years = 1): array
    {
        $years = max(1, min(10, $years));
        if ($type === 'domain') {
            $domain = Db::table('domain')->where('id', $id)->find();
            if (!$domain) return ['ok' => false, 'error' => '域名不存在'];
            if (self::hasUnpaidRenewal('domain_id', $id)) return ['ok' => false, 'error' => '已有待支付的续费账单'];
            $tld = Db::table('domain_tld')->where('tld', $domain['tld'])->find();
            $user = Db::table('user')->where('id', $domain['user_id'])->find();
            $currency = strtoupper((string)($user['currency'] ?? base_currency())) ?: base_currency();
            $raw = (float)($tld['renew_price'] ?? $domain['price']);
            $price = convert_currency($raw, (string)($tld['currency'] ?? base_currency()), $currency);
            $orderId = self::createRenewalOrder($domain['user_id'], [
                'product_id' => 0, 'type' => 'renewal', 'domain' => $domain['domain'], 'qty' => $years,
                'cycle' => 'annual', 'unit_price' => $price, 'setup_fee' => 0,
                'amount' => round($price * $years, 2), 'host_id' => 0, 'domain_id' => $id,
                'name' => '域名续费 ' . $domain['domain'] . ' (' . $years . ' 年)',
            ], $currency);
        } else {
            $host = Db::table('host')->where('id', $id)->find();
            if (!$host) return ['ok' => false, 'error' => '服务不存在'];
            if (self::hasUnpaidRenewal('host_id', $id)) return ['ok' => false, 'error' => '已有待支付的续费账单'];
            $product = Db::table('product')->where('id', $host['product_id'])->find();
            if (!$product) return ['ok' => false, 'error' => '产品不存在'];
            $user = Db::table('user')->where('id', $host['user_id'])->find();
            $currency = strtoupper((string)($user['currency'] ?? base_currency())) ?: base_currency();
            $price = product_price((int)$host['product_id'], $host['cycle'], $currency);
            $orderId = self::createRenewalOrder($host['user_id'], [
                'product_id' => $host['product_id'], 'type' => 'renewal', 'domain' => $host['domain'], 'qty' => 1,
                'cycle' => $host['cycle'], 'unit_price' => $price['price'], 'setup_fee' => 0,
                'amount' => $price['price'], 'host_id' => $id, 'domain_id' => 0,
                'name' => $product['name'] . ' 续费',
            ], $currency);
        }
        $invoice = Db::table('invoice')->where('order_id', $orderId)->find();
        return ['ok' => true, 'order_id' => $orderId, 'invoice_id' => (int)($invoice['id'] ?? 0)];
    }

    public static function createUpgradeOrder(int $hostId, int $productId, string $cycle): array
    {
        $host = Db::table('host')->where('id', $hostId)->find();
        if (!$host) return ['ok' => false, 'error' => '服务不存在'];
        $quote = self::quoteUpgrade($hostId, $productId, $cycle);
        if (!$quote['ok']) return $quote;
        if ($quote['payable'] <= 0.01) {
            self::applyUpgrade($hostId, $productId, $cycle);
            return ['ok' => true, 'free' => true, 'invoice_id' => 0];
        }
        $orderNo = order_no();
        $user = Db::table('user')->where('id', $host['user_id'])->find();
        $currency = strtoupper((string)($user['currency'] ?? base_currency())) ?: base_currency();
        $orderId = Db::table('order')->insert([
            'order_no' => $orderNo, 'user_id' => $host['user_id'], 'status' => 'pending',
            'total' => $quote['payable'], 'discount' => 0, 'tax' => 0, 'credit' => 0,
            'paid_amount' => 0, 'currency' => $currency, 'coupon_id' => 0,
            'note' => '服务升级 #' . $hostId, 'ip' => client_ip(), 'created_at' => now(),
        ]);
        Db::table('order_item')->insert([
            'order_id' => $orderId, 'product_id' => $productId, 'domain' => $host['domain'],
            'type' => 'upgrade', 'qty' => 1, 'cycle' => $cycle,
            'unit_price' => $quote['new_price'], 'setup_fee' => 0,
            'options' => json_encode(['credit' => $quote['credit']], JSON_UNESCAPED_UNICODE),
            'amount' => $quote['payable'], 'status' => 'pending', 'host_id' => $hostId, 'domain_id' => 0,
        ]);
        $invoice = self::createInvoice($host['user_id'], [[
            'description' => '服务升级：' . $quote['product']['name'] . ' (' . cycle_text($cycle) . ')',
            'amount' => $quote['payable'], 'qty' => 1,
        ]], ['order_id' => $orderId, 'note' => '升级订单 ' . $orderNo, 'send_mail' => true]);
        return ['ok' => true, 'invoice_id' => $invoice['id'], 'order_id' => $orderId, 'payable' => $quote['payable']];
    }

    /* ---------------------------- 暂停 / 终止 / 过期 ---------------------------- */
    public static function suspendOverdue(): int
    {
        $days = (int)cfg('suspend_days', 3);
        $deadline = date('Y-m-d H:i:s', strtotime('-' . $days . ' days'));
        $hosts = Db::table('host')->where('status', 'active')->whereRaw('next_due < ?', [$deadline])->limit(100)->select();
        $n = 0;
        foreach ($hosts as $host) {
            $res = Provision::suspend((int)$host['id']);
            if ($res['ok']) {
                Db::table('host')->where('id', $host['id'])->update(['status' => 'suspended', 'updated_at' => now()]);
                hook('host.suspended', ['host_id' => $host['id']]);
                $n++;
            }
        }
        return $n;
    }

    public static function terminateOverdue(): int
    {
        $days = (int)cfg('terminate_days', 30);
        $deadline = date('Y-m-d H:i:s', strtotime('-' . $days . ' days'));
        $hosts = Db::table('host')->where('status', 'suspended')->whereRaw('next_due < ?', [$deadline])->limit(50)->select();
        $n = 0;
        foreach ($hosts as $host) {
            $res = Provision::terminate((int)$host['id']);
            if ($res['ok']) {
                Db::table('host')->where('id', $host['id'])->update(['status' => 'terminated', 'updated_at' => now()]);
                hook('host.terminated', ['host_id' => $host['id']]);
                $n++;
            }
        }
        return $n;
    }

    public static function expireDomains(): int
    {
        $rows = Db::table('domain')->where('status', 'active')->whereRaw('expire_date < ?', [now()])->limit(200)->select();
        foreach ($rows as $row) {
            Db::table('domain')->where('id', $row['id'])->update(['status' => 'expired', 'updated_at' => now()]);
            hook('domain.expired', ['domain_id' => $row['id']]);
        }
        return count($rows);
    }

    /* ---------------------------- 余额 / 退款 / 分佣 ---------------------------- */
    public static function addBalance(int $userId, float $amount, string $remark = '', string $gateway = 'manual'): bool
    {
        if (abs($amount) < 0.001) return false;
        $user = Db::table('user')->where('id', $userId)->find();
        if (!$user) return false;
        Db::table('user')->where('id', $userId)->increment('balance', $amount);
        Db::table('transaction')->insert([
            'user_id' => $userId, 'invoice_id' => 0, 'gateway' => $gateway,
            'trade_no' => 'B' . date('YmdHis') . random_int(1000, 9999), 'amount' => $amount,
            'fee' => 0, 'currency' => strtoupper((string)($user['currency'] ?? base_currency())) ?: base_currency(),
            'status' => 'success', 'remark' => $remark, 'created_at' => now(),
        ]);
        hook('balance.changed', ['user_id' => $userId, 'amount' => $amount, 'remark' => $remark]);
        return true;
    }

    public static function refund(int $invoiceId, float $amount, string $reason = ''): array
    {
        $invoice = Db::table('invoice')->where('id', $invoiceId)->find();
        if (!$invoice) return ['ok' => false, 'error' => '账单不存在'];
        $amount = round(min($amount, (float)$invoice['paid']), 2);
        if ($amount <= 0) return ['ok' => false, 'error' => '无可退款金额'];
        Db::transaction(function () use ($invoice, $amount, $reason) {
            $remaining = round((float)$invoice['paid'] - $amount, 2);
            $full = $remaining <= 0.001;
            Db::table('invoice')->where('id', $invoice['id'])->update([
                'status' => $full ? 'refunded' : $invoice['status'],
                'paid' => max(0, $remaining),
                'paid_at' => $full ? null : $invoice['paid_at'],
            ]);
            Db::table('transaction')->insert([
                'user_id' => $invoice['user_id'], 'invoice_id' => $invoice['id'], 'gateway' => 'refund',
                'trade_no' => 'R' . date('YmdHis') . random_int(1000, 9999), 'amount' => -$amount,
                'fee' => 0, 'currency' => $invoice['currency'], 'status' => 'success',
                'remark' => $reason, 'created_at' => now(),
            ]);
            Db::table('user')->where('id', $invoice['user_id'])->increment('balance', $amount);
        });
        hook('invoice.refunded', ['invoice_id' => $invoiceId, 'amount' => $amount, 'reason' => $reason]);
        return ['ok' => true, 'amount' => $amount];
    }

    protected static function affiliateCommission(int $orderId): void
    {
        if ((string)cfg('affiliate_enabled', '0') !== '1') return;
        $order = Db::table('order')->where('id', $orderId)->find();
        if (!$order) return;
        $user = Db::table('user')->where('id', $order['user_id'])->find();
        if (!$user || !$user['referred_by']) return;
        $aff = Db::table('affiliate')->where('user_id', $user['referred_by'])->where('status', 1)->find();
        if (!$aff) return;
        $exists = Db::table('affiliate_log')->where('order_id', $orderId)->exists();
        if ($exists) return;
        $commission = round((float)$order['total'] * (float)$aff['rate'] / 100, 2);
        if ($commission <= 0) return;
        Db::table('affiliate')->where('id', $aff['id'])->increment('earnings', $commission, ['balance' => $aff['balance'] + $commission]);
        Db::table('affiliate_log')->insert([
            'affiliate_id' => $aff['id'], 'order_id' => $orderId, 'amount' => $commission,
            'type' => 'commission', 'created_at' => now(),
        ]);
        hook('affiliate.commission', ['affiliate_id' => $aff['id'], 'order_id' => $orderId, 'amount' => $commission]);
    }
}
