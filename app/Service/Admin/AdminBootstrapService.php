<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace App\Service\Admin;

use App\Dao\AdminPermissionDao;
use App\Dao\AdminRoleDao;
use App\Dao\AdminRolePermissionDao;
use App\Dao\AdminUserDao;
use App\Model\AdminPermission;
use App\Model\AdminRole;
use App\Model\AdminUser;
use App\Service\AbstractService;
use App\Support\Mobile;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use InvalidArgumentException;

/**
 * 管理后台账号、角色、权限的初始化，由 `admin:create` / `admin:sync-permissions` 两个命令调用。
 *
 * 可安全重复执行：角色、权限、角色-权限授权关系都是 find-or-create；只有 AdminUser
 * 按 username 唯一，重复用户名会被拒绝。
 */
class AdminBootstrapService extends AbstractService
{
    public const SUPER_ADMIN_ROLE_NAME = 'super_admin';

    /**
     * 代码里所有 #[RequiresPermission(...)] 用到的权限编码全集。
     *
     * **新增一个 #[RequiresPermission('some.code')] 时必须同步加到这里**，部署后执行
     * `admin:sync-permissions`。否则 admin_permissions 表里没有这个编码，
     * 包括超级管理员在内的所有角色访问该接口都会 403。
     *
     * @var array<int, array{code: string, module: string, name: string, type: string}>
     */
    public const KNOWN_PERMISSIONS = [
        ['code' => 'admin_user.view', 'module' => 'system', 'name' => '管理员账号查看', 'type' => 'action'],
        ['code' => 'admin_user.manage', 'module' => 'system', 'name' => '管理员账号管理', 'type' => 'action'],
        ['code' => 'role.view', 'module' => 'system', 'name' => '角色权限查看', 'type' => 'action'],
        ['code' => 'role.manage', 'module' => 'system', 'name' => '角色权限管理', 'type' => 'action'],
        ['code' => 'operation_log.view', 'module' => 'system', 'name' => '操作日志查看', 'type' => 'action'],
        ['code' => 'setting.manage', 'module' => 'system', 'name' => '系统配置（回调域名、图片存储）', 'type' => 'action'],
        ['code' => 'supplier.view', 'module' => 'product', 'name' => '供应商查看', 'type' => 'action'],
        ['code' => 'supplier.manage', 'module' => 'product', 'name' => '供应商管理', 'type' => 'action'],
        ['code' => 'supplier_product.view', 'module' => 'product', 'name' => '供应商商品查看', 'type' => 'action'],
        ['code' => 'supplier_product.manage', 'module' => 'product', 'name' => '供应商商品管理', 'type' => 'action'],
        ['code' => 'product.view', 'module' => 'product', 'name' => '平台商品查看', 'type' => 'action'],
        ['code' => 'product.manage', 'module' => 'product', 'name' => '平台商品管理', 'type' => 'action'],
        ['code' => 'risk.view', 'module' => 'risk', 'name' => '风控查看（号段、黑名单、通道维护）', 'type' => 'action'],
        ['code' => 'risk.manage', 'module' => 'risk', 'name' => '风控管理（黑名单、通道维护）', 'type' => 'action'],
        ['code' => 'merchant.view', 'module' => 'merchant', 'name' => '商户查看（含资金流水）', 'type' => 'action'],
        ['code' => 'merchant.manage', 'module' => 'merchant', 'name' => '商户管理（资料、密钥、启停）', 'type' => 'action'],
        ['code' => 'merchant.price', 'module' => 'merchant', 'name' => '商户商品与价格', 'type' => 'action'],
        ['code' => 'merchant.balance', 'module' => 'merchant', 'name' => '商户加款扣款', 'type' => 'action'],
        ['code' => 'merchant.credit', 'module' => 'merchant', 'name' => '商户授信额度（允许余额扣到负数）', 'type' => 'action'],
        ['code' => 'funding.view', 'module' => 'merchant', 'name' => '加款申请查看（含付款账号、收款配置）', 'type' => 'action'],
        ['code' => 'funding.review', 'module' => 'merchant', 'name' => '加款申请审核（入账）、付款账号审核', 'type' => 'action'],
        ['code' => 'funding.config', 'module' => 'merchant', 'name' => '收款配置（收款账户、分配给商户）', 'type' => 'action'],
        ['code' => 'announcement.manage', 'module' => 'merchant', 'name' => '商户公告（发布、编辑、下线、删除）', 'type' => 'action'],
        ['code' => 'order.view', 'module' => 'order', 'name' => '订单查看（含导出）', 'type' => 'action'],
        ['code' => 'order.manage', 'module' => 'order', 'name' => '订单处理（查单、异常订单置成功/失败、手动回调、手动补单）', 'type' => 'action'],
        ['code' => 'order.reverse', 'module' => 'order', 'name' => '订单冲正（成功改失败并退款）', 'type' => 'action'],
        ['code' => 'after_sale.view', 'module' => 'after_sale', 'name' => '售后查看', 'type' => 'action'],
        ['code' => 'after_sale.manage', 'module' => 'after_sale', 'name' => '售后处理（回复、内部备注、关闭）', 'type' => 'action'],
        ['code' => 'after_sale.refund', 'module' => 'after_sale', 'name' => '售后退款（给商户退余额）', 'type' => 'action'],
        ['code' => 'after_sale.category', 'module' => 'after_sale', 'name' => '售后分类管理', 'type' => 'action'],
    ];

    /**
     * 预置角色的初始权限，只在角色不存在时按这里建一次，之后在后台怎么改都不会被覆盖。
     * 业务模块上线后在这里补上各角色该有的权限。
     *
     * @var array<string, array{remark: string, permissions: list<string>}>
     */
    public const PRESET_ROLES = [
        '运营' => [
            'remark' => '日常业务运营',
            'permissions' => [
                'supplier.view', 'supplier.manage', 'supplier_product.view', 'supplier_product.manage',
                'product.view', 'product.manage', 'risk.view', 'risk.manage',
                'merchant.view', 'merchant.manage', 'merchant.price', 'announcement.manage',
                'order.view', 'order.manage', 'after_sale.view', 'after_sale.manage',
            ],
        ],
        '财务' => [
            'remark' => '资金与对账',
            'permissions' => ['operation_log.view', 'merchant.view', 'merchant.balance', 'merchant.credit', 'order.view', 'funding.view', 'funding.review', 'funding.config', 'after_sale.view', 'after_sale.refund'],
        ],
    ];

    #[Inject]
    protected AdminUserDao $adminUserDao;

    #[Inject]
    protected AdminRoleDao $adminRoleDao;

    #[Inject]
    protected AdminPermissionDao $adminPermissionDao;

    #[Inject]
    protected AdminRolePermissionDao $adminRolePermissionDao;

    /**
     * 创建一个拥有当前已知全部权限的超级管理员账号，find-or-create 角色/权限/授权关系，
     * 只有最终的 AdminUser 行是本次调用真正新建的东西。
     */
    public function createSuperAdmin(string $username, string $password, ?string $realName = null, ?string $mobile = null): AdminUser
    {
        $username = trim($username);
        $realName = $this->resolveRealName($realName, $username);

        $this->validate($username, $password);
        if ($mobile !== null && $mobile !== '') {
            $mobile = $this->normalizeMobile($mobile);
        } else {
            $mobile = null;
        }

        return Db::transaction(function () use ($username, $password, $realName, $mobile) {
            $role = $this->ensureSuperAdminRole();
            $this->ensureRoleHasKnownPermissions($role);
            $this->ensurePresetRoles();

            return $this->adminUserDao->create([
                'username' => $username,
                'password' => password_hash($password, PASSWORD_BCRYPT),
                'real_name' => $realName,
                'mobile' => $mobile,
                'role_id' => $role->id,
                'status' => 'active',
            ]);
        });
    }

    /**
     * 命令行解封管理员账号（admin:unlock）：改回启用、连续输错次数清零。
     * 唯一的超级管理员被密码错误封禁时，后台没人能解封，靠这个兜底。
     *
     * @throws InvalidArgumentException 用户名不存在
     */
    public function unlockAdmin(string $username): AdminUser
    {
        $adminUser = $this->adminUserDao->findByUsername(trim($username));
        if ($adminUser === null) {
            throw new InvalidArgumentException("管理员账号不存在：{$username}");
        }
        $this->adminUserDao->update($adminUser->id, ['status' => 'active', 'login_failures' => 0]);

        return $adminUser;
    }

    /**
     * 命令行设置管理员手机号（admin:set-mobile）。平台启用了短信后，没有手机号的管理员登不上后台，
     * 唯一的超级管理员没设置手机号、或者换了手机时，靠这个兜底。
     *
     * @throws InvalidArgumentException 用户名不存在、手机号不对
     */
    public function setAdminMobile(string $username, string $mobile): AdminUser
    {
        $adminUser = $this->adminUserDao->findByUsername(trim($username));
        if ($adminUser === null) {
            throw new InvalidArgumentException("管理员账号不存在：{$username}");
        }
        $mobile = $this->normalizeMobile($mobile);
        $this->adminUserDao->update($adminUser->id, ['mobile' => $mobile]);

        return $this->adminUserDao->find($adminUser->id) ?? $adminUser;
    }

    /**
     * 把 KNOWN_PERMISSIONS 里的权限补齐到超级管理员角色上（缺的权限行一并建出来）。
     * 新增权限编码后，已有的超级管理员账号不会自动拿到——createSuperAdmin() 只在
     * 新建账号时顺带补一次——部署后执行 `admin:sync-permissions` 调这里。幂等。
     * 还没有超级管理员角色（从没执行过 admin:create）时什么都不建，返回 null。
     *
     * @return null|int 这次新授予的权限数
     */
    public function syncSuperAdminPermissions(): ?int
    {
        $role = $this->findSuperAdminRole();
        if ($role === null) {
            return null;
        }

        return Db::transaction(function () use ($role) {
            $this->ensurePresetRoles();

            return $this->ensureRoleHasKnownPermissions($role);
        });
    }

    public function ensurePermission(string $code): AdminPermission
    {
        $permission = $this->adminPermissionDao->findByCode($code);
        if ($permission) {
            return $permission;
        }
        foreach (self::KNOWN_PERMISSIONS as $definition) {
            if ($definition['code'] === $code) {
                return $this->adminPermissionDao->create($definition);
            }
        }

        throw new InvalidArgumentException("未知的权限编码：{$code}");
    }

    private function normalizeMobile(string $mobile): string
    {
        return Mobile::normalize($mobile) ?? throw new InvalidArgumentException("手机号不正确：{$mobile}");
    }

    private function validate(string $username, string $password): void
    {
        if ($username === '') {
            throw new InvalidArgumentException('username 不能为空');
        }

        if ($password === '') {
            throw new InvalidArgumentException('密码不能为空');
        }

        if ($this->adminUserDao->findByUsername($username)) {
            throw new InvalidArgumentException("用户名「{$username}」已存在");
        }
    }

    private function resolveRealName(?string $realName, string $username): string
    {
        $realName = $realName !== null ? trim($realName) : '';

        return $realName !== '' ? $realName : $username;
    }

    private function findSuperAdminRole(): ?AdminRole
    {
        return $this->adminRoleDao->newQuery()->where('name', self::SUPER_ADMIN_ROLE_NAME)->first();
    }

    private function ensureSuperAdminRole(): AdminRole
    {
        $role = $this->findSuperAdminRole();
        if ($role) {
            return $role;
        }

        return $this->adminRoleDao->create([
            'name' => self::SUPER_ADMIN_ROLE_NAME,
            'is_system' => true,
            'remark' => '超级管理员，拥有全部权限',
        ]);
    }

    private function ensurePresetRoles(): void
    {
        foreach (self::PRESET_ROLES as $name => $preset) {
            if ($this->adminRoleDao->newQuery()->where('name', $name)->exists()) {
                continue;
            }
            $role = $this->adminRoleDao->create(['name' => $name, 'is_system' => true, 'remark' => $preset['remark']]);
            foreach ($preset['permissions'] as $code) {
                $this->adminRolePermissionDao->create([
                    'role_id' => $role->id,
                    'permission_id' => $this->ensurePermission($code)->id,
                ]);
            }
        }
    }

    /**
     * @return int 新授予的权限数
     */
    private function ensureRoleHasKnownPermissions(AdminRole $role): int
    {
        $granted = 0;
        foreach (self::KNOWN_PERMISSIONS as $definition) {
            $permission = $this->ensurePermission($definition['code']);

            // 先查后插而不是直接 create() 再 catch 唯一约束冲突：这个方法只会被
            // admin:create / admin:sync-permissions 这两个单进程、串行执行的 CLI 命令调用，不存在并发写入
            // 同一个 (role_id, permission_id) 的场景，先查后插足够幂等，也比 try/catch
            // 唯一约束异常更直白。
            $alreadyGranted = $this->adminRolePermissionDao->newQuery()
                ->where('role_id', $role->id)
                ->where('permission_id', $permission->id)
                ->exists();

            if (! $alreadyGranted) {
                $this->adminRolePermissionDao->create([
                    'role_id' => $role->id,
                    'permission_id' => $permission->id,
                ]);
                ++$granted;
            }
        }

        return $granted;
    }
}
