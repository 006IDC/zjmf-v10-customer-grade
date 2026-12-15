<?php
namespace addon\six_customer_grade\controller\clientarea;
use addon\six_customer_grade\service\Grades;

final class GradeController extends \app\event\controller\PluginBaseController
{
    public function overview()
    {
        $clientId=(int)get_client_id();
        if ($clientId<=0) return json(['status'=>401,'msg'=>'请先登录']);
        if ((int)get_client_id(false)!==$clientId)
            return json(['status'=>404,'msg'=>'请使用主客户账户查看等级']);
        try {
            $result=Grades::client($clientId);
            return json($result);
        } catch (\Throwable $error) {
            error_log('[SixCustomerGrade] Customer overview failed: '.get_class($error));
            return json(['status'=>500,'msg'=>'等级暂不可用，请稍后重试']);
        }
    }
}
