<?php
use think\facade\Route;

// Public route middleware; only the native new-purchase quote response is adapted.
app()->middleware->route(\addon\six_customer_grade\middleware\QuoteMiddleware::class);

Route::group(DIR_ADMIN.'/v1', function () {
    foreach ([
        ['get','customer_grade/grade','gradeList','grade_list'],
        ['post','customer_grade/grade','createGrade','create_grade'],
        ['put','customer_grade/grade/:id','updateGrade','update_grade'],
        ['post','customer_grade/client/batch','batchClients','batch_clients'],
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
