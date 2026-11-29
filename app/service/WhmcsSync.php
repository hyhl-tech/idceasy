<?php
/**
 * WHMCS 远程调用客户端（供同步插件使用）
 */
namespace app\service;

class WhmcsSync
{
    public static function call(array $cfg, string $action, array $params = []): array
    {
        $url = rtrim((string)($cfg['api_url'] ?? ''), '/') . '/includes/api.php';
        $post = array_merge([
            'identifier' => (string)($cfg['identifier'] ?? ''),
            'secret' => (string)($cfg['secret'] ?? ''),
            'action' => $action,
            'responsetype' => 'json',
        ], $params);
        $verify = !isset($cfg['verify']) || (bool)$cfg['verify'];
        $timeout = max(5, (int)($cfg['timeout'] ?? 30));
        $attempts = 0;
        $lastError = '';
        while ($attempts < 2) {
            $attempts++;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query($post),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => $verify,
                CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
                CURLOPT_USERAGENT => 'idceasy/' . \think\App::version(),
            ]);
            $body = curl_exec($ch);
            $error = curl_error($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($body === false) {
                $lastError = '网络错误：' . $error;
                if ($attempts < 2) usleep(300000);
                continue;
            }
            $json = json_decode((string)$body, true);
            if (!is_array($json)) {
                $lastError = '返回格式异常（HTTP ' . $code . '）：' . mb_substr((string)$body, 0, 200);
                if ($attempts < 2 && $code >= 500) { usleep(300000); continue; }
                return ['result' => 'error', 'message' => $lastError];
            }
            return $json;
        }
        return ['result' => 'error', 'message' => $lastError ?: 'WHMCS 请求失败'];
    }
}
