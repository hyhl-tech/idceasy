<?php
/**
 * idceasy 插件基类
 */
namespace plugins;

abstract class PluginBase
{
    protected array $config = [];

    public function setConfig(array $config): void
    {
        $this->config = $config;
    }

    public function config(string $key = '', $default = null)
    {
        if ($key === '') return $this->config;
        return array_key_exists($key, $this->config) && $this->config[$key] !== ''
            ? $this->config[$key] : $default;
    }

    /** 插件元信息：id/title/version/author/description/fields[]/requires[] */
    abstract public function info(): array;

    public function fields(): array
    {
        return $this->info()['fields'] ?? [];
    }

    public function test(): array
    {
        return ['ok' => true, 'msg' => '该插件无需连通性测试'];
    }

    /** 可选生命周期：启用 / 停用 / 升级时执行 */
    public function install(): void
    {
    }

    public function uninstall(): void
    {
    }

    public function upgrade(string $fromVersion): void
    {
    }

    /** 检查运行条件；返回空字符串表示通过 */
    public function checkRequirements(): string
    {
        $requires = $this->info()['requires'] ?? [];
        if (!is_array($requires)) return '';
        if (!empty($requires['php']) && version_compare(PHP_VERSION, (string)$requires['php'], '<')) {
            return '需要 PHP ' . $requires['php'] . ' 或更高版本';
        }
        foreach ((array)($requires['extensions'] ?? []) as $ext) {
            if (!extension_loaded((string)$ext)) return '缺少 PHP 扩展：' . $ext;
        }
        if (!empty($requires['core']) && version_compare(\think\App::version(), (string)$requires['core'], '<')) {
            return '需要 idceasy ' . $requires['core'] . ' 或更高版本';
        }
        if (!empty($requires['plugins'])) {
            foreach ((array)$requires['plugins'] as $type => $names) {
                foreach ((array)$names as $name) {
                    if (!\think\Plugin::enabled((string)$type, (string)$name)) {
                        return '依赖插件未启用：' . $type . '/' . $name;
                    }
                }
            }
        }
        return '';
    }

    protected function log(string $message, array $context = []): void
    {
        log_write('plugin', $message, $context);
    }
}
