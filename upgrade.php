<?php
/**
 * idceasy 数据库升级入口
 *
 * 用法：
 *   1. 浏览器登录后台后访问 /upgrade.php，点击「执行升级」；
 *   2. 或 CLI：php upgrade.php --force
 *
 * 升级是幂等的，可重复执行。升级前请备份数据库。
 */
declare(strict_types=1);

define('IDCEASY_VERSION', '2.0.0');
define('BASE_PATH', __DIR__);
define('CORE_PATH', BASE_PATH . '/core');
define('APP_PATH', BASE_PATH . '/app');
define('PLUGIN_PATH', BASE_PATH . '/plugins');
define('DATA_PATH', BASE_PATH . '/data');

if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (is_file($file) && !str_ends_with($file, '.php')) return false;
}

spl_autoload_register(function (string $class): void {
    $map = ['think\\Query' => CORE_PATH . '/Db.php', 'think\\HttpException' => CORE_PATH . '/App.php'];
    if (isset($map[$class])) { require_once $map[$class]; return; }
    foreach (['think\\' => CORE_PATH . '/', 'app\\' => APP_PATH . '/', 'plugins\\' => PLUGIN_PATH . '/'] as $prefix => $dir) {
        if (!str_starts_with($class, $prefix)) continue;
        $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) { require_once $file; return; }
    }
});

require_once CORE_PATH . '/App.php';
\think\App::boot();

$isCli = PHP_SAPI === 'cli';
if (!\think\App::$installed) {
    if ($isCli) { echo "idceasy 尚未安装，请先运行 install.php\n"; exit(1); }
    header('Location: install.php');
    exit;
}

if (!$isCli && !current_admin()) {
    header('Location: admin/login');
    exit;
}

$result = null;
$pending = \app\service\Migrator::pending();
if ($isCli) {
    $result = \app\service\Migrator::run();
    echo "idceasy upgrade -> " . \app\service\Migrator::VERSION . "\n";
    foreach ($result['log'] as $line) echo ' - ' . $line . "\n";
    echo "done\n";
    exit(0);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!\think\Session::verify((string)($_POST['_token'] ?? ''))) {
        $result = ['ok' => false, 'error' => '页面已过期，请刷新后重试'];
    } else {
        try {
            $result = \app\service\Migrator::run();
            $pending = \app\service\Migrator::pending();
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}
function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>升级 idceasy</title>
<style>
body{margin:0;background:#f6f8fb;color:#344054;font:14px/1.7 -apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif}
.wrap{max-width:760px;margin:0 auto;padding:40px 20px}
.card{background:#fff;border:1px solid #e4e7ec;border-radius:14px;padding:24px;box-shadow:0 1px 2px rgba(16,24,40,.04)}
h1{font-size:22px;margin:0 0 6px;color:#101828}
p{color:#667085;margin:0 0 14px}
.badge{display:inline-block;padding:2px 9px;border-radius:20px;font-size:12px;background:#eff4ff;color:#2563eb}
.badge.ok{background:#ecfdf3;color:#027a48}.badge.err{background:#fef3f2;color:#b42318}
.btn{display:inline-flex;align-items:center;height:40px;padding:0 18px;border-radius:9px;border:1px solid #2563eb;background:#2563eb;color:#fff;font-size:14px;font-weight:600;cursor:pointer;text-decoration:none}
.btn.ghost{background:#fff;color:#344054;border-color:#d0d5dd}
ul{padding-left:20px;color:#475467}
.log{background:#0f172a;color:#cbd5e1;border-radius:9px;padding:14px;font-size:12.5px;line-height:1.8;white-space:pre-wrap}
code{background:#f2f4f7;padding:2px 6px;border-radius:5px}
</style>
</head>
<body>
<div class="wrap">
  <div class="card">
    <h1>idceasy 数据库升级</h1>
    <p>当前版本 <span class="badge"><?= h(\app\service\Migrator::currentVersion()) ?></span> → 目标版本 <span class="badge ok"><?= h(\app\service\Migrator::VERSION) ?></span></p>
    <?php if ($result): ?>
      <?php if (!empty($result['ok'])): ?>
        <div class="alert ok" style="background:#ecfdf3;border:1px solid #d1fadf;color:#027a48;border-radius:10px;padding:12px 14px;margin-bottom:14px">升级执行完成。</div>
        <div class="log"><?= h(implode("\n", $result['log'] ?? [])) ?></div>
      <?php else: ?>
        <div class="alert err" style="background:#fef3f2;border:1px solid #fecdca;color:#b42318;border-radius:10px;padding:12px 14px;margin-bottom:14px">升级失败：<?= h($result['error'] ?? '未知错误') ?></div>
      <?php endif; ?>
    <?php endif; ?>

    <?php if ($pending): ?>
      <h3 style="margin:18px 0 8px">待执行项（<?= count($pending) ?>）</h3>
      <ul><?php foreach ($pending as $item): ?><li><?= h($item) ?></li><?php endforeach; ?></ul>
      <form method="post">
        <input type="hidden" name="_token" value="<?= h(\think\Session::token()) ?>">
        <button class="btn" type="submit">执行升级</button>
        <a class="btn ghost" href="admin/">返回后台</a>
      </form>
    <?php else: ?>
      <p style="margin-top:18px"><span class="badge ok">数据库已是最新</span></p>
      <a class="btn ghost" href="admin/">返回后台</a>
    <?php endif; ?>
    <p style="margin-top:18px;font-size:12.5px">升级前请备份数据库与 <code>config/database.php</code>。升级脚本为幂等操作，可安全重复执行。</p>
  </div>
</div>
</body>
</html>
