<?php
namespace addon\six_customer_grade\service;

use app\admin\model\AuthRuleModel;

final class Access
{
    public static function allowed(string $method): bool
    {
        $adminId = (int)get_admin_id();
        if ($adminId < 1 || app('http')->getName() !== 'admin') return false;
        if ($adminId === 1) return true;
        $rule = 'addon\\six_customer_grade\\controller\\GradeController::'.$method;
        return in_array($rule, (new AuthRuleModel())->getAdminAuthRule($adminId), true);
    }
}
