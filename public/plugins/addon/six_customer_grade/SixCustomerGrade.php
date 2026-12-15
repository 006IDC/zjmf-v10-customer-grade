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
    public function upgrade()
    {
        Schema::install();
        // V10 discovers hook methods at installation only. Preserve existing rows and enablement.
        \think\facade\Db::transaction(static function () {
            $status = \think\facade\Db::name('plugin')->where('module','addon')->where('name','SixCustomerGrade')
                ->lock(true)->value('status');
            if ($status === null) return;
            foreach (['clientarea_view_append','after_host_refund','six_grade_discount_at_payment',
                'order_paid', 'after_order_refund', 'five_minute_cron'] as $name) {
                $hook = ['module'=>'addon', 'plugin'=>'SixCustomerGrade', 'name'=>$name];
                if (!\think\facade\Db::name('plugin_hook')->where($hook)->value('id')) {
                    \think\facade\Db::name('plugin_hook')->insert($hook + ['status'=>(int)$status]);
                }
            }
        });
        return true;
    }

    public function clientareaViewAppend($event)
    {
        $view = [$event['page_type'] ?? '', $event['view_html'] ?? ''];
        if (($event['public_themes'] ?? '') !== 'pc/default'
            || !in_array($view, [['home','home'], ['clientarea_index','account']], true)) return [];
        try {
            Grades::requireSingleProvider();
            $id = (int)\think\facade\Db::name('plugin')->where('module','addon')
                ->where('name','SixCustomerGrade')->where('status',1)->value('id');
            if (!$id) return [];
            $base = '/plugins/addon/six_customer_grade/template/assets/badge.';
            $v = rawurlencode($this->info['version']);
            return [
                'head'=>'<link rel="stylesheet" href="'.$base.'css?v='.$v.'">',
                'body'=>'<script defer src="'.$base.'js?v='.$v.'" data-six-grade-id="'.$id.'" data-page="'.$view[1].'"></script>',
            ];
        } catch (\Throwable $e) {
            return [];
        }
    }

    // A temporarily disabled addon must retain assignments and the exact
    // per-item financial history for audit and future rollback.
    public function uninstall() { return AutoGrade::restoreAll(); }

    public function clientDiscountByAmount($event) { return Grades::quote((array)$event); }
    public function beforeOrderCreate($event) { return Grades::before((array)$event); }
    public function afterOrderCreate($event) { return Grades::after((array)$event); }
    public function orderPaid($event)
    {
        // Keep the normal grade refresh independent of the new optional receipt.
        try {
            AutoGrade::captureDiscountAtPayment((array)$event);
        } catch (\Throwable $e) {
            error_log('[SixCustomerGrade] Renewal discount snapshot unavailable');
        }
        AutoGrade::onOrder((array)$event);
    }
    public function afterHostRefund($event) { AutoGrade::onHostRefund((array)$event); }
    public function sixGradeDiscountAtPayment($event) { return AutoGrade::discountAtPayment((array)$event); }
    public function afterOrderRefund($event) { AutoGrade::onOrder((array)$event,false); }
    public function fiveMinuteCron($event) { AutoGrade::expire(); }
}
