<?php
namespace addon\six_customer_grade;

use addon\six_customer_grade\service\Grades;
use addon\six_customer_grade\service\Schema;
use addon\six_customer_grade\service\AutoGrade;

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
    public function uninstall() { return AutoGrade::restoreAll(); }

    public function clientDiscountByAmount($event) { return Grades::quote((array)$event); }
    public function beforeOrderCreate($event) { return Grades::before((array)$event); }
    public function afterOrderCreate($event) { return Grades::after((array)$event); }
    public function orderPaid($event) { AutoGrade::onOrder((array)$event); }
    public function afterOrderRefund($event) { AutoGrade::onOrder((array)$event,false); }
    public function fiveMinuteCron($event) { AutoGrade::expire(); }
}
