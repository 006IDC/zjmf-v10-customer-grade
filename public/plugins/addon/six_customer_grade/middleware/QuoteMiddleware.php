<?php
namespace addon\six_customer_grade\middleware;

use addon\six_customer_grade\service\Quote;
use addon\six_customer_grade\service\AutoGrade;
use think\facade\Db;
use think\response\Json;

final class QuoteMiddleware
{
    public function handle($request, \Closure $next)
    {
        // Renew quotes use the host's stored amount. Refresh a managed host
        // before V10 calculates either a quote or the payable renewal order.
        if (in_array($request->method(),['GET','POST'],true)
            && preg_match('~(?:^|/)host/(\d+)/renew$~D',$request->pathinfo(),$match)) {
            $hostId=(int)$match[1];
            $clientId=(int)Db::name('addon_six_customer_grade_renew_host')->alias('rh')
                ->join('host h','h.id=rh.host_id')->where('rh.host_id',$hostId)->value('h.client_id');
            $authenticatedClient=(int)($request->client_id??0);
            $authenticatedAdmin=(int)($request->admin_id??0);
            if ($clientId>0 && (($authenticatedClient===$clientId && app('http')->getName()==='home')
                || ($authenticatedAdmin>0 && app('http')->getName()==='admin'))
                && AutoGrade::policy()['renew_enabled']) AutoGrade::syncClientRenew($clientId);
        }
        $response = $next($request);
        if (!($response instanceof Json) || $response->getCode() !== 200
            || app('http')->getName() !== 'home' || $request->method() !== 'POST'
            || $request->controller() !== 'Product' || $request->action() !== 'moduleCalculatePrice') {
            return $response;
        }
        $body = $response->getData();
        if (!is_array($body) || (int)($body['status'] ?? 0) !== 200) return $response;
        $param = $request->param();
        $param['product_id'] = (int)$request->route('id');
        if ($param['product_id'] <= 0) return $response;
        $adjusted = Quote::adjust($param, $body);
        if ($adjusted === $body) return $response;
        // Let the same native response encode again, even if a prior middleware read it.
        $response->data($adjusted)->content(null);
        return $response;
    }
}
