<?php
use think\facade\Route;
// The native plugin manager has no disable callback. Its Model before_update
// event runs inside the manager's transaction, so a failed restoration aborts
// the disable operation instead of leaving discounted host prices behind.
\think\facade\Event::listen('model.app\\admin\\model\\PluginModel.BeforeUpdate', static function ($plugin) {
    if ((string)$plugin->name !== 'SixCustomerGrade' || (string)$plugin->module !== 'addon'
        || (int)$plugin->status !== 0) return;
    if (!\addon\six_customer_grade\service\AutoGrade::restoreAll())
        throw new \RuntimeException('续费金额已被外部修改，请先核对并恢复，再停用用户等级插件');
    \think\facade\Db::name('addon_six_customer_grade_policy')->where('id',1)->update(['renew_enabled'=>0]);
});
\think\facade\Event::listen('model.app\\common\\model\\HostModel.BeforeUpdate', static function ($host) {
    \addon\six_customer_grade\service\AutoGrade::preserveNativeRenewal($host);
});
\think\facade\Event::listen('model.app\\common\\model\\HostModel.AfterRead', static function ($host) {
    \addon\six_customer_grade\service\AutoGrade::syncNativeRenewalRead($host);
});
Route::get('console/v1/customer-grade/me','\\addon\\six_customer_grade\\controller\\clientarea\\GradeController@overview')->append(['_plugin'=>'six_customer_grade','_controller'=>'grade','_action'=>'overview'])->middleware([\app\http\middleware\ParamFilter::class,\app\http\middleware\CheckHome::class]);

// Public route middleware; only the native new-purchase quote response is adapted.
app()->middleware->route(\addon\six_customer_grade\middleware\QuoteMiddleware::class);

Route::group(DIR_ADMIN.'/v1', function () {
    foreach ([
        ['get','customer_grade/grade','gradeList','grade_list'],
        ['get','customer_grade/policy','policy','policy'],
        ['put','customer_grade/policy','savePolicy','save_policy'],
        ['get','customer_grade/renew-hosts','renewHosts','renew_hosts'],
        ['post','customer_grade/renew-hosts','setRenewHosts','set_renew_hosts'],
        ['post','customer_grade/grade','createGrade','create_grade'],
        ['put','customer_grade/grade/:id','updateGrade','update_grade'],
        ['post','customer_grade/client/batch','batchClients','batch_clients'],
        ['get','customer_grade/grade/:grade_id/members','gradeMembers','grade_members'],
        ['get','customer_grade/client/:client_id','clientGrade','client_grade'],
        ['put','customer_grade/client/:client_id','assignGrade','assign_grade'],
        ['delete','customer_grade/client/:client_id','revokeGrade','revoke_grade'],
    ] as $route) {
        Route::{$route[0]}($route[1],
            '\\addon\\six_customer_grade\\controller\\GradeController@'.$route[2])
            ->append(['_plugin'=>'six_customer_grade',
                '_controller'=>'grade','_action'=>$route[3]]);
    }
})->middleware(\app\http\middleware\CheckAdmin::class)
  ->middleware(\app\http\middleware\ParamFilter::class);
