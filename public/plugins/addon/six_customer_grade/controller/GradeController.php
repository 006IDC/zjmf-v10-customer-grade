<?php
namespace addon\six_customer_grade\controller;

use addon\six_customer_grade\service\Grades;
use addon\six_customer_grade\service\Access;
use app\event\controller\PluginAdminBaseController;

final class GradeController extends PluginAdminBaseController
{
    public function gradeList() {
        if (!Access::allowed(__FUNCTION__)) return $this->denied();
        return json(Grades::listing());
    }
    public function createGrade() {
        if (!Access::allowed(__FUNCTION__)) return $this->denied();
        return json(Grades::save($this->request->param()));
    }
    public function updateGrade() {
        if (!Access::allowed(__FUNCTION__)) return $this->denied();
        return json(Grades::save($this->request->param(), (int)$this->request->param('id')));
    }
    public function clientGrade() {
        if (!Access::allowed(__FUNCTION__)) return $this->denied();
        $clientId = (int)$this->request->param('client_id');
        if ($this->scopeDenied($clientId)) return json(['status'=>400,'msg'=>lang('permission_denied')]);
        return json(Grades::client($clientId));
    }
    public function gradeMembers() {
        if (!Access::allowed('gradeList'))return $this->denied();
        $result=Grades::memberIds((int)$this->request->param('grade_id'),(int)$this->request->param('page',1));
        if (($result['status']??0)!==200)return json($result);
        $result['data']['ids']=array_values(array_filter($result['data']['ids'],function($id){return !$this->scopeDenied($id);}));
        $result['data']['visible_count']=count($result['data']['ids']);
        unset($result['data']['total']);
        return json($result);
    }
    public function assignGrade() {
        if (!Access::allowed(__FUNCTION__)) return $this->denied();
        $clientId = (int)$this->request->param('client_id');
        if ($this->scopeDenied($clientId)) return json(['status'=>400,'msg'=>lang('permission_denied')]);
        return json(Grades::grant($clientId,
            (int)$this->request->param('grade_id')));
    }
    public function revokeGrade() {
        if (!Access::allowed(__FUNCTION__)) return $this->denied();
        $clientId = (int)$this->request->param('client_id');
        if ($this->scopeDenied($clientId)) return json(['status'=>400,'msg'=>lang('permission_denied')]);
        return json(Grades::revoke($clientId));
    }
    public function batchClients() {
        $ids=$this->request->param('client_ids');
        // Revocation requires an explicit zero. Missing or malformed input must never revoke a grant.
        $raw=$this->request->param('grade_id');
        if ((!is_int($raw) && !is_string($raw)) || (string)(int)$raw !== (string)$raw)
            return json(['status'=>400,'msg'=>'请选择目标等级或明确撤销等级']);
        $gradeId=(int)$raw;
        if (!is_array($ids) || !$ids || count($ids)>100 || $gradeId<0 || ($gradeId>0 && !Access::allowed('assignGrade')) || ($gradeId===0 && !Access::allowed('revokeGrade'))) return $this->denied();
        foreach ($ids as $id) if (!is_int($id) || $id<=0 || $this->scopeDenied($id)) return $this->denied();
        return json(Grades::batchClients($ids,$gradeId));
    }
    private function denied()
    {
        return json(['status'=>404,'msg'=>lang('permission_denied')]);
    }
    // Match the host's customer-detail scope contract before reading or changing a grant.
    private function scopeDenied(int $clientId): bool
    {
        foreach ((array)hook('plugin_check_client_limit', ['client_id'=>$clientId]) as $scope) {
            if (isset($scope['status']) && (int)$scope['status'] === 400) return true;
        }
        return false;
    }
}
