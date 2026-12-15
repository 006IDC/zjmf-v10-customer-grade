<?php
namespace addon\six_customer_grade\middleware;

use addon\six_customer_grade\service\Quote;
use think\response\Json;

final class QuoteMiddleware
{
    public function handle($request, \Closure $next)
    {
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
