<?php
namespace addon\six_customer_grade\controller\clientarea;
use addon\six_customer_grade\service\Grades;

final class GradeController extends \app\event\controller\PluginBaseController
{
    public function overview()
    {
        return $this->withClient(static function(int $clientId) {
            $result=Grades::client($clientId);
            return $result['data']??[];
        });
    }
}
