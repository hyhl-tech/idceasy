<?php
/**
 * 后台：角色与权限矩阵
 */
namespace app\controller\admin;

use think\Db;
use think\HttpException;
use think\Response;

class Role extends Base
{
    protected string $perm = 'staff';

    public function index(): Response
    {
        $roles = Db::table('admin_role')->order('id')->select();
        foreach ($roles as &$role) {
            $role['staff_count'] = (int)Db::table('admin')->where('role_id', $role['id'])->count();
            $role['permissions_list'] = json_decode((string)$role['permissions'], true) ?: [];
        }
        unset($role);
        return $this->view('role_list', ['roles' => $roles]);
    }

    public function create(): Response
    {
        if (!$this->request->isPost()) return $this->redirect(admin_url('/roles'));
        $name = trim((string)$this->request->param('name'));
        if ($name === '') return $this->error('请填写角色名称');
        $id = Db::table('admin_role')->insert([
            'name' => $name, 'permissions' => json_encode(['dashboard.*'], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);
        $this->logAction('创建角色', ['id' => $id, 'name' => $name]);
        return $this->success('角色已创建，请配置权限', admin_url('/role/' . $id . '/permissions'));
    }

    public function permissions(int $id): Response
    {
        $role = Db::table('admin_role')->where('id', $id)->find();
        if (!$role) return $this->error('角色不存在', admin_url('/roles'));
        if ($this->request->isPost()) {
            if ($id === 1) return $this->error('超级管理员拥有全部权限，无需修改');
            $perms = array_values(array_filter(array_map('strval', (array)$this->request->param('perms', []))));
            // 允许通配符；去重
            $perms = array_values(array_unique($perms));
            Db::table('admin_role')->where('id', $id)->update([
                'permissions' => json_encode($perms, JSON_UNESCAPED_UNICODE),
            ]);
            $this->logAction('保存角色权限', ['id' => $id, 'perms' => $perms]);
            return $this->success('权限已保存', admin_url('/role/' . $id . '/permissions'));
        }
        $current = json_decode((string)$role['permissions'], true) ?: [];
        $catalog = admin_permissions();
        $staffCount = (int)Db::table('admin')->where('role_id', $id)->count();
        return $this->view('role_permissions', compact('role', 'current', 'catalog', 'staffCount'));
    }

    public function delete(int $id): Response
    {
        if (!$this->request->isPost()) return $this->redirect(admin_url('/roles'));
        if ($id === 1) return $this->error('内置超级管理员角色不能删除');
        if (Db::table('admin')->where('role_id', $id)->exists()) return $this->error('该角色下仍有员工');
        Db::table('admin_role')->where('id', $id)->delete();
        $this->logAction('删除角色', ['id' => $id]);
        return $this->success('角色已删除', admin_url('/roles'));
    }
}
