<?php
namespace addon\six_customer_grade;

use addon\six_customer_grade\service\Grades;
use addon\six_customer_grade\service\Schema;

final class SixCustomerGrade extends \app\common\lib\Plugin
{
    public $info = [
        'name'=>'SixCustomerGrade',
        'title'=>'V10 用户等级插件（开源版）',
        'description'=>'按客户授予、按商品配置的新购减免',
        'author'=>'006IDC',
        'version'=>'1.0.0',
    ];

    public function install() { Grades::requireSingleProvider(); Schema::install(); return true; }
    public function upgrade() { Schema::install(); return true; }

    // A temporarily disabled addon must retain assignments and the exact
    // per-item financial history for audit and future rollback.
    public function uninstall() { return true; }

    public function clientDiscountByAmount($event) { return Grades::quote((array)$event); }
    public function beforeOrderCreate($event) { return Grades::before((array)$event); }
    public function afterOrderCreate($event) { return Grades::after((array)$event); }
}
