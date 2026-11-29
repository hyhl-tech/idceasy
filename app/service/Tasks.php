<?php
/**
 * 计划任务集合：续费账单、暂停、终止、域名过期、邮件队列、状态同步、清理
 */
namespace app\service;

use think\Db;
use think\Plugin;

class Tasks
{
    public static function definitions(): array
    {
        return [
            'invoice' => ['title' => '生成续费账单', 'desc' => '为即将到期的服务与域名生成账单'],
            'suspend' => ['title' => '暂停逾期服务', 'desc' => '逾期超过设定天数的服务自动暂停'],
            'terminate' => ['title' => '终止长期欠费', 'desc' => '暂停超过设定天数的服务自动删除'],
            'expire' => ['title' => '标记过期域名', 'desc' => '将已过期的域名标记为 expired'],
            'mail' => ['title' => '发送邮件队列', 'desc' => '处理待发送邮件，最多 100 封'],
            'domain_sync' => ['title' => '同步域名状态', 'desc' => '从注册商拉取到期时间与状态（最多 20 个）'],
            'ticket_close' => ['title' => '关闭闲置工单', 'desc' => '关闭超过设定天数无回复的已回复工单'],
            'supplier_products' => ['title' => '同步货源产品', 'desc' => '对开启自动同步的货源拉取产品并更新售价'],
            'supplier_services' => ['title' => '同步货源服务', 'desc' => '从上游同步服务状态与到期时间'],
            'cancel_requests' => ['title' => '处理到期取消', 'desc' => '对到达取消日期的服务执行上游终止'],
            'cleanup' => ['title' => '清理历史日志', 'desc' => '删除 90 天前的邮件/API 日志与 180 天前的任务日志'],
            'hook' => ['title' => '触发插件定时钩子', 'desc' => '执行 addon 插件的 cron.run 钩子'],
        ];
    }

    public static function run(string $task): array
    {
        $defs = self::definitions();
        if (!isset($defs[$task])) return ['ok' => false, 'output' => '未知任务'];
        $lock = self::lock();
        if ($lock === false) return ['ok' => false, 'output' => '已有定时任务正在运行，本次跳过'];
        $start = microtime(true);
        try {
            $output = self::execute($task);
            $status = 'success';
        } catch (\Throwable $e) {
            $output = '失败：' . $e->getMessage();
            $status = 'failed';
            log_write('cron', $task . ' ' . $e->getMessage());
        }
        self::unlock($lock);
        $duration = round(microtime(true) - $start, 3);
        Db::table('cron_log')->insert([
            'task' => $task, 'status' => $status, 'output' => $output,
            'duration' => $duration, 'created_at' => now(),
        ]);
        return ['ok' => $status === 'success', 'output' => $output, 'duration' => $duration];
    }

    /** 防止并发执行 */
    protected static function lock()
    {
        $file = DATA_PATH . '/cache/cron.lock';
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $fp = @fopen($file, 'c');
        if (!$fp) return true;
        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);
            return false;
        }
        fwrite($fp, (string)getmypid() . ' ' . now());
        fflush($fp);
        return $fp;
    }

    protected static function unlock($fp): void
    {
        if (is_resource($fp)) {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    public static function runAll(): array
    {
        $results = [];
        foreach (array_keys(self::definitions()) as $task) {
            $results[$task] = self::run($task);
        }
        return $results;
    }

    protected static function execute(string $task): string
    {
        switch ($task) {
            case 'invoice':
                $days = (int)cfg('renewal_days', 14);
                $res = Billing::generateRenewals($days);
                return '生成续费账单 ' . $res['created'] . ' 张（提前 ' . $days . ' 天）';
            case 'suspend':
                return '暂停服务 ' . Billing::suspendOverdue() . ' 个';
            case 'terminate':
                return '终止服务 ' . Billing::terminateOverdue() . ' 个';
            case 'expire':
                return '标记过期域名 ' . Billing::expireDomains() . ' 个';
            case 'mail':
                $res = Mailer::processQueue(100);
                return '邮件发送成功 ' . $res['sent'] . ' 封，失败 ' . $res['failed'] . ' 封';
            case 'domain_sync':
                $rows = Db::table('domain')->where('status', 'active')->order('updated_at')->limit(20)->select();
                $ok = 0;
                $fail = 0;
                foreach ($rows as $row) {
                    $res = DomainService::sync((int)$row['id']);
                    $res['ok'] ? $ok++ : $fail++;
                }
                return '同步域名 ' . $ok . ' 个，失败 ' . $fail . ' 个';
            case 'supplier_products':
                $suppliers = Db::table('supplier')->where('auto_sync', 1)->where('status', 1)->select();
                $created = 0;
                $updated = 0;
                $failed = 0;
                foreach ($suppliers as $supplier) {
                    $res = \app\service\Supplier::syncProducts((int)$supplier['id'], [
                        'create_new' => false, 'update_existing' => true, 'auto_price' => true, 'publish' => true,
                    ]);
                    if (empty($res['ok'])) { $failed++; continue; }
                    $created += (int)($res['created'] ?? 0);
                    $updated += (int)($res['updated'] ?? 0);
                }
                return '货源产品同步：新增 ' . $created . '，更新 ' . $updated . '，失败 ' . $failed . ' 个货源';
            case 'supplier_services':
                $suppliers = Db::table('supplier')->where('auto_sync', 1)->where('status', 1)->select();
                $synced = 0;
                $failed = 0;
                foreach ($suppliers as $supplier) {
                    $res = \app\service\Supplier::syncServices((int)$supplier['id'], 100);
                    if (empty($res['ok'])) { $failed++; continue; }
                    $synced += (int)($res['synced'] ?? 0);
                }
                return '货源服务同步：更新 ' . $synced . ' 个，失败 ' . $failed . ' 个货源';
            case 'cancel_requests':
                $rows = Db::table('host')->whereIn('status', ['active', 'suspended'])
                    ->whereNotNull('cancel_at')->whereRaw('cancel_at <= ?', [now()])->limit(50)->select();
                $n = 0;
                $fail = 0;
                foreach ($rows as $row) {
                    $res = Provision::terminate((int)$row['id']);
                    if (!empty($res['ok'])) {
                        Db::table('host')->where('id', $row['id'])->update(['status' => 'terminated', 'updated_at' => now()]);
                        hook('host.terminated', ['host_id' => (int)$row['id'], 'reason' => '客户申请取消']);
                        $n++;
                    } else {
                        $fail++;
                        log_write('host', '到期取消失败 #' . $row['id'] . ': ' . ($res['error'] ?? ''));
                    }
                }
                return '处理到期取消 ' . $n . ' 个，失败 ' . $fail . ' 个';
            case 'ticket_close':
                $days = max(1, (int)cfg('ticket_auto_close_days', 7));
                $n = Db::table('ticket')->where('status', 'answered')
                    ->whereRaw('last_reply_at < ?', [date('Y-m-d H:i:s', strtotime('-' . $days . ' days'))])
                    ->update(['status' => 'closed']);
                return '关闭闲置工单 ' . $n . ' 个';
            case 'cleanup':
                $e = Db::table('email_log')->whereRaw('created_at < ?', [date('Y-m-d H:i:s', strtotime('-90 days'))])->delete();
                $a = Db::table('api_log')->whereRaw('created_at < ?', [date('Y-m-d H:i:s', strtotime('-90 days'))])->delete();
                $c = Db::table('cron_log')->whereRaw('created_at < ?', [date('Y-m-d H:i:s', strtotime('-180 days'))])->delete();
                $n = 0;
                $s = 0;
                try { $n = Db::table('notification_log')->whereRaw('created_at < ?', [date('Y-m-d H:i:s', strtotime('-90 days'))])->delete(); } catch (\Throwable $ex) {}
                try { $s = Db::table('supplier_log')->whereRaw('created_at < ?', [date('Y-m-d H:i:s', strtotime('-180 days'))])->delete(); } catch (\Throwable $ex) {}
                return '清理日志：邮件 ' . $e . '、API ' . $a . '、任务 ' . $c . '、通知 ' . $n . '、货源 ' . $s;
            case 'hook':
                Plugin::hook('cron.run', ['time' => now()]);
                return '插件定时钩子已触发';
        }
        return '无操作';
    }
}
