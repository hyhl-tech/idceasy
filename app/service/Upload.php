<?php
/**
 * 文件上传（工单附件等）
 */
namespace app\service;

class Upload
{
    public const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    public const FILE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt', 'log', 'zip', 'rar', '7z', 'doc', 'docx', 'xls', 'xlsx', 'csv'];
    public const MIME = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
        'application/pdf' => 'pdf', 'text/plain' => 'txt', 'application/zip' => 'zip',
        'application/x-rar-compressed' => 'rar', 'application/x-7z-compressed' => '7z',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'text/csv' => 'csv', 'application/octet-stream' => '',
    ];

    /**
     * @return array{ok:bool,path?:string,name?:string,error?:string}
     */
    public static function ticket(?array $file): array
    {
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return ['ok' => true, 'path' => '', 'name' => ''];
        }
        if ((string)cfg('ticket_attachment_enabled', '1') !== '1') return ['ok' => false, 'error' => '工单附件已关闭'];
        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) return ['ok' => false, 'error' => '上传失败，错误码 ' . $file['error']];
        $maxMb = max(1, (int)cfg('ticket_attachment_size', 5));
        if (($file['size'] ?? 0) > $maxMb * 1024 * 1024) return ['ok' => false, 'error' => '附件不能超过 ' . $maxMb . 'MB'];
        $original = (string)($file['name'] ?? 'file');
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $mime = '';
        if (function_exists('finfo_open')) {
            $fi = finfo_open(FILEINFO_MIME_TYPE);
            if ($fi) {
                $mime = (string)finfo_file($fi, $file['tmp_name']);
                finfo_close($fi);
            }
        }
        if ($mime !== '' && isset(self::MIME[$mime]) && self::MIME[$mime] !== '') $ext = self::MIME[$mime];
        if (!in_array($ext, self::FILE_EXT, true)) return ['ok' => false, 'error' => '不支持的文件类型：' . $ext];
        $dir = BASE_PATH . '/public/uploads/tickets/' . date('Ym');
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return ['ok' => false, 'error' => '无法创建上传目录'];
        $name = date('Ym') . '/' . bin2hex(random_bytes(12)) . '.' . $ext;
        $target = BASE_PATH . '/public/uploads/tickets/' . $name;
        if (!@move_uploaded_file($file['tmp_name'], $target)) return ['ok' => false, 'error' => '无法保存附件'];
        return ['ok' => true, 'path' => 'uploads/tickets/' . $name, 'name' => mb_substr($original, 0, 120)];
    }
}
