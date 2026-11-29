<?php
/**
 * 自定义字段：让后台可以给客户、服务、域名、订单、账单、工单增加任意字段。
 */
namespace app\service;

use think\Db;

class CustomFields
{
    public const ENTITIES = [
        'client' => '客户',
        'host' => '服务',
        'domain' => '域名',
        'order' => '订单',
        'invoice' => '账单',
        'ticket' => '工单',
    ];

    public const TYPES = [
        'text' => '单行文本', 'textarea' => '多行文本', 'number' => '数字', 'email' => '邮箱',
        'url' => '网址', 'date' => '日期', 'select' => '下拉选择', 'radio' => '单选',
        'checkbox' => '开关', 'multiselect' => '多选',
    ];

    public static function fields(string $entity, string $mode = 'admin'): array
    {
        if (!array_key_exists($entity, self::ENTITIES)) return [];
        $q = Db::table('custom_field')->where('entity', $entity)->where('active', 1);
        if ($mode === 'client') $q->where('show_client', 1);
        elseif ($mode === 'admin') $q->where('show_admin', 1);
        $rows = $q->order('sort')->order('id')->select();
        foreach ($rows as &$row) $row['options_list'] = self::parseOptions((string)($row['options'] ?? ''));
        unset($row);
        return $rows;
    }

    public static function parseOptions(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') return [];
        $json = json_decode($raw, true);
        if (is_array($json)) {
            $out = [];
            foreach ($json as $k => $v) {
                if (is_array($v)) $out[] = ['value' => (string)($v['value'] ?? $v['key'] ?? ''), 'label' => (string)($v['label'] ?? $v['value'] ?? '')];
                else $out[] = ['value' => (string)$k, 'label' => (string)$v];
            }
            return $out;
        }
        $out = [];
        foreach (preg_split('/\r?\n/', $raw) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $parts = array_map('trim', explode('|', $line, 2));
            $out[] = ['value' => $parts[0], 'label' => $parts[1] ?? $parts[0]];
        }
        return $out;
    }

    public static function values(string $entity, int $entityId): array
    {
        if ($entityId <= 0) return [];
        $rows = Db::table('custom_value')->where(['entity' => $entity, 'entity_id' => $entityId])->select();
        $out = [];
        foreach ($rows as $row) $out[(int)$row['field_id']] = (string)$row['value'];
        return $out;
    }

    public static function value(string $entity, int $entityId, string $name, $default = '')
    {
        $field = Db::table('custom_field')->where(['entity' => $entity, 'name' => $name])->find();
        if (!$field) return $default;
        $row = Db::table('custom_value')->where(['field_id' => $field['id'], 'entity_id' => $entityId])->find();
        return $row ? (string)$row['value'] : ($field['default_value'] ?? $default);
    }

    public static function save(string $entity, int $entityId, array $input): void
    {
        if ($entityId <= 0 || !array_key_exists($entity, self::ENTITIES)) return;
        foreach (self::fields($entity, 'all') as $field) {
            $name = (string)$field['name'];
            if (!array_key_exists($name, $input)) {
                if (($field['type'] ?? '') === 'checkbox' && ($field['required'] ?? 0)) {
                    $input[$name] = '0';
                } else {
                    continue;
                }
            }
            $raw = $input[$name];
            if (is_array($raw)) $raw = implode(',', array_map('strval', $raw));
            $value = trim((string)$raw);
            if (!empty($field['required']) && $value === '') {
                throw new \RuntimeException('请填写：' . $field['label']);
            }
            $exists = Db::table('custom_value')->where(['field_id' => $field['id'], 'entity_id' => $entityId])->find();
            $data = ['value' => $value, 'updated_at' => now()];
            if ($exists) {
                Db::table('custom_value')->where('id', $exists['id'])->update($data);
            } else {
                Db::table('custom_value')->insert($data + [
                    'field_id' => (int)$field['id'], 'entity' => $entity, 'entity_id' => $entityId,
                ]);
            }
        }
    }

    public static function render(string $entity, int $entityId, string $mode = 'admin'): string
    {
        if (!array_key_exists($entity, self::ENTITIES)) return '';
        $fields = self::fields($entity, $mode);
        if (!$fields) return '';
        $values = self::values($entity, $entityId);
        $html = '';
        foreach ($fields as $field) {
            $id = (int)$field['id'];
            $name = 'cf[' . e($field['name']) . ']';
            $value = $values[$id] ?? (string)($field['default_value'] ?? '');
            $type = (string)($field['type'] ?? 'text');
            $required = !empty($field['required']) ? ' required' : '';
            $label = '<label>' . e($field['label']) . (!empty($field['required']) ? ' <span style="color:var(--danger)">*</span>' : '') . '</label>';
            $control = '';
            switch ($type) {
                case 'textarea':
                    $control = '<textarea name="' . $name . '" rows="3"' . $required . '>' . e($value) . '</textarea>';
                    break;
                case 'select':
                    $control = '<select name="' . $name . '"' . $required . '><option value="">请选择</option>';
                    foreach ($field['options_list'] as $opt) {
                        $control .= '<option value="' . e($opt['value']) . '"' . ($value === $opt['value'] ? ' selected' : '') . '>' . e($opt['label']) . '</option>';
                    }
                    $control .= '</select>';
                    break;
                case 'radio':
                    $control = '<div class="flex" style="flex-wrap:wrap;gap:8px 16px">';
                    foreach ($field['options_list'] as $opt) {
                        $control .= '<label class="check"><input type="radio" name="' . $name . '" value="' . e($opt['value']) . '"'
                            . ($value === $opt['value'] ? ' checked' : '') . '> ' . e($opt['label']) . '</label>';
                    }
                    $control .= '</div>';
                    break;
                case 'checkbox':
                    $control = '<label class="check"><input type="checkbox" name="' . $name . '" value="1"'
                        . ($value === '1' ? ' checked' : '') . '> 是</label>';
                    break;
                case 'multiselect':
                    $selected = array_map('trim', explode(',', $value));
                    $control = '<select name="' . $name . '[]" multiple size="5">';
                    foreach ($field['options_list'] as $opt) {
                        $control .= '<option value="' . e($opt['value']) . '"' . (in_array($opt['value'], $selected, true) ? ' selected' : '') . '>' . e($opt['label']) . '</option>';
                    }
                    $control .= '</select>';
                    break;
                case 'number':
                    $control = '<input type="number" step="any" name="' . $name . '" value="' . e($value) . '"' . $required . '>';
                    break;
                case 'email':
                    $control = '<input type="email" name="' . $name . '" value="' . e($value) . '"' . $required . '>';
                    break;
                case 'url':
                    $control = '<input type="url" name="' . $name . '" value="' . e($value) . '"' . $required . '>';
                    break;
                case 'date':
                    $control = '<input type="date" name="' . $name . '" value="' . e($value) . '"' . $required . '>';
                    break;
                default:
                    $control = '<input type="text" name="' . $name . '" value="' . e($value) . '"' . $required . '>';
            }
            $help = !empty($field['help']) ? '<div class="form-help">' . e($field['help']) . '</div>' : '';
            $html .= '<div class="form-row">' . $label . $control . $help . '</div>';
        }
        return $html;
    }

    /** 只读展示（会员中心详情页） */
    public static function renderValues(string $entity, int $entityId, string $mode = 'client'): string
    {
        $fields = self::fields($entity, $mode);
        if (!$fields) return '';
        $values = self::values($entity, $entityId);
        $rows = [];
        foreach ($fields as $field) {
            $value = $values[(int)$field['id']] ?? (string)($field['default_value'] ?? '');
            if ($value === '') continue;
            if (($field['type'] ?? '') === 'checkbox') $value = $value === '1' ? '是' : '否';
            if (in_array($field['type'] ?? '', ['select', 'radio', 'multiselect'], true)) {
                $labels = [];
                $selected = array_map('trim', explode(',', (string)$value));
                foreach ($field['options_list'] as $opt) {
                    if (in_array($opt['value'], $selected, true)) $labels[] = $opt['label'];
                }
                if ($labels) $value = implode(' / ', $labels);
            }
            $rows[] = '<span class="k">' . e($field['label']) . '</span><span class="v">' . e($value) . '</span>';
        }
        return $rows ? '<div class="kv">' . implode('', $rows) . '</div>' : '';
    }
}
