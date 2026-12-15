<?php
namespace app\common\model {
    class ProductModel {
        public function productCalculatePrice($param) {
            $GLOBALS['native_calls'][] = $param;
            return $GLOBALS['native_quote'];
        }
    }
}
namespace addon\six_customer_grade\service {
    class Grades {
        public static function captureNativeQuote(array $param): array {
            $GLOBALS['plain_calls'][] = $param;
            return $GLOBALS['captured'];
        }
        public static function adoptNativeQuote(array $own): void {
            $GLOBALS['adopted_quotes'][] = $own;
        }
    }
}
namespace think\response {
    class Json {
        public $headers = ['X-Fixture'=>'kept'];
        public $cookies = ['synthetic'=>'kept'];
        private $code;
        private $payload;
        private $body;
        public function __construct(array $data, int $code = 200) {
            $this->code=$code; $this->payload=$data; $this->body=json_encode($data);
        }
        public function getCode(): int { return $this->code; }
        public function getData(): array { return $this->payload; }
        public function data($data): self { $this->payload=$data; return $this; }
        public function content($body): self { $this->body=$body; return $this; }
        public function getContent(): string { return $this->body ?? json_encode($this->payload, JSON_HEX_TAG); }
    }
}
namespace {
    function get_client_id() { ++$GLOBALS['identity_reads']; return $GLOBALS['client_id']; }
    function hook($name, $param) {
        if ($name !== 'apply_promo_code') throw new \RuntimeException('unexpected hook');
        $GLOBALS['hook_calls'][] = $param;
        return $GLOBALS['coupon_hooks'][$param['qty']] ?? [];
    }
    function app($name) {
        if ($name !== 'http') throw new \RuntimeException('unexpected app');
        return new class {
            public function getName() { return $GLOBALS['app_name']; }
        };
    }
    class FakeRequest {
        private $routeName;
        private $method;
        private $params;
        public function __construct($routeName, $method, $params) {
            $this->routeName=$routeName; $this->method=$method; $this->params=$params;
        }
        public function controller() { return 'Product'; }
        public function action() { return $this->routeName === 'quote' ? 'moduleCalculatePrice' : 'other'; }
        public function route($key) { return $key === 'id' ? '3' : null; }
        public function method() { return $this->method; }
        public function pathinfo() { return '/console/v1/product/3/quote'; }
        public function param() { return $this->params; }
    }
    require __DIR__.'/../public/plugins/addon/six_customer_grade/service/Quote.php';
    require __DIR__.'/../public/plugins/addon/six_customer_grade/middleware/QuoteMiddleware.php';
    use addon\six_customer_grade\service\Quote;
    use addon\six_customer_grade\middleware\QuoteMiddleware;
    use think\response\Json;

    function ok($condition, $message) {
        if (!$condition) throw new \RuntimeException($message);
        echo "PASS {$message}\n";
    }
    function coupon($discount='10.00', $id=7, $exclusive=1) {
        return ['status'=>200,'data'=>['discount'=>$discount,'id'=>$id,
            'exclude_with_client_level'=>$exclusive]];
    }
    function fixture($qty=2) {
        $GLOBALS['identity_reads']=0; $GLOBALS['client_id']=9; $GLOBALS['app_name']='home';
        $GLOBALS['hook_calls']=[]; $GLOBALS['plain_calls']=[]; $GLOBALS['native_calls']=[];
        $GLOBALS['adopted_quotes']=[];
        $GLOBALS['coupon_hooks']=[1=>[coupon()],$qty=>[coupon()]];
        $price=number_format(100*$qty,2,'.','');
        $original=['status'=>200,'data'=>[
            'price'=>$price,'price_total'=>number_format(100*$qty-10,2,'.',''),
            'price_promo_code_discount'=>'10.00','price_client_level_discount'=>'0.00',
            'discount'=>'0.00','discount_order_price'=>'100.00',
            'duration'=>2592000,'sub_host'=>[],
        ]];
        $plain=['status'=>200,'data'=>[
            'price'=>$price,'price_total'=>number_format(90*$qty,2,'.',''),
            'discount'=>'10.00','discount_order_price'=>'100.00',
            'duration'=>2592000,'sub_host'=>[],
        ]];
        $GLOBALS['native_quote']=$original;
        $GLOBALS['captured']=['quote'=>$plain,'own_quotes'=>[
            ['client_id'=>9,'product_id'=>3,'discount'=>'10.00']]];
        return [['product_id'=>3,'qty'=>$qty,'config_options'=>[
            'promo_code'=>'SYNTHETIC','billing_cycle'=>'monthly',
            'customfield'=>['promo_code'=>'SYNTHETIC','other'=>'keep'],
            'event_promotion'=>'EVENT'], 'customfield'=>['promo_code'=>'SYNTHETIC','module'=>'keep']],$original];
    }
    function unchanged($param, $original, $label) {
        ok(Quote::adjust($param,$original)===$original && !$GLOBALS['adopted_quotes'],$label);
    }

    [$param,$original]=fixture(2);
    $result=Quote::adjust($param,$original);
    ok($result['data']['discount']==='10.00'
        && $result['data']['price_client_level_discount']==='10.00'
        && $result['data']['price_total']==='180.00'
        && $GLOBALS['adopted_quotes']=== [['client_id'=>9,'product_id'=>3,'discount'=>'10.00']],
        'two units: one coupon and one grade quote adopted');
    ok(count($GLOBALS['hook_calls'])===2 && $GLOBALS['hook_calls'][0]['qty']===1
        && $GLOBALS['hook_calls'][1]['qty']===2
        && $GLOBALS['hook_calls'][0]['price']==='100.00'
        && $GLOBALS['hook_calls'][0]['duration']===2592000
        && $GLOBALS['hook_calls'][0]['product_id']===3
        && $GLOBALS['hook_calls'][0]['promo_code']==='SYNTHETIC',
        'coupon evidence uses native unit price and same code/product/period');
    $plainParam=$GLOBALS['plain_calls'][0];
    ok(!isset($plainParam['config_options']['promo_code'])
        && !isset($plainParam['config_options']['customfield']['promo_code'])
        && $plainParam['config_options']['customfield']['other']==='keep'
        && $plainParam['config_options']['event_promotion']==='EVENT'
        && $plainParam['config_options']['billing_cycle']==='monthly'
        && !isset($plainParam['customfield']['promo_code'])
        && $plainParam['customfield']['module']==='keep',
        'plain quote drops only coupon mirrors');
    [$param,$original]=fixture(3);
    $param['qty']='3';
    $result=Quote::adjust($param,$original);
    ok($result['data']['price_client_level_discount']==='20.00'
        && $result['data']['price_total']==='270.00','three units and request string quantity');

    [$param,$original]=fixture(2);
    $result=Quote::calculate($param);
    ok(count($GLOBALS['native_calls'])===1 && $GLOBALS['native_calls'][0]===$param
        && $result['data']['price_total']==='180.00','calculate calls native ProductModel first');

    [$param,$original]=fixture(1); unchanged($param,$original,'qty one unchanged');
    [$param,$original]=fixture(2); $GLOBALS['client_id']=0; unchanged($param,$original,'visitor unchanged');
    [$param,$original]=fixture(2); $original['status']=400; unchanged($param,$original,'native refusal unchanged');
    [$param,$original]=fixture(2); $original['data']['price_promo_code_discount']='0.00'; unchanged($param,$original,'zero coupon unchanged');
    [$param,$original]=fixture(2); $original['data']['discount']='10.00'; unchanged($param,$original,'existing grade unit discount unchanged');
    [$param,$original]=fixture(2); $original['data']['price_client_level_discount']='10.00'; unchanged($param,$original,'existing partial grade unchanged');
    [$param,$original]=fixture(2); $GLOBALS['coupon_hooks'][2]=[coupon('20.00')]; unchanged($param,$original,'non-once coupon unchanged');
    [$param,$original]=fixture(2); $GLOBALS['coupon_hooks'][1]=[coupon('10.00',7,0)]; unchanged($param,$original,'nonexclusive coupon unchanged');
    [$param,$original]=fixture(2); $GLOBALS['coupon_hooks'][2]=[coupon('10.00',8)]; unchanged($param,$original,'different coupon id unchanged');
    [$param,$original]=fixture(2); $GLOBALS['coupon_hooks'][1]=[coupon(),coupon('10.00',8)]; unchanged($param,$original,'multiple successful coupon providers unchanged');
    [$param,$original]=fixture(2); $GLOBALS['captured']['quote']['status']=400; unchanged($param,$original,'plain native refusal unchanged');
    [$param,$original]=fixture(2); $GLOBALS['captured']['quote']['data']['price']='201.00'; unchanged($param,$original,'changed plain base price unchanged');
    [$param,$original]=fixture(2); unset($GLOBALS['captured']['quote']['data']['discount_order_price']); unchanged($param,$original,'missing plain discount base unchanged');
    [$param,$original]=fixture(2); $GLOBALS['captured']['quote']['data']['duration']=31536000; unchanged($param,$original,'changed period unchanged');
    [$param,$original]=fixture(2); $GLOBALS['captured']['quote']['data']['sub_host']=[['price'=>'1.00']]; unchanged($param,$original,'changed child host unchanged');
    [$param,$original]=fixture(2); $GLOBALS['captured']['own_quotes']=[]; $GLOBALS['captured']['quote']['data']['discount']='0.00'; unchanged($param,$original,'activity excludes all grade unchanged');
    [$param,$original]=fixture(2); $GLOBALS['captured']['own_quotes']=[]; unchanged($param,$original,'no grade eligibility unchanged');
    [$param,$original]=fixture(2); $GLOBALS['captured']['own_quotes'][]=$GLOBALS['captured']['own_quotes'][0]; unchanged($param,$original,'ambiguous own grade quotes unchanged');
    [$param,$original]=fixture(2); $GLOBALS['captured']['quote']['data']['discount']='11.00'; unchanged($param,$original,'foreign plain grade discount unchanged');
    [$param,$original]=fixture(2); $original['data']['price_total']='5.00'; unchanged($param,$original,'negative adjusted total unchanged');

    [$param,$original]=fixture(2);
    $single = new Json($original);
    (new QuoteMiddleware())->handle(new FakeRequest('quote','POST',['qty'=>1]+$param),function()use($single){return $single;});
    ok(!$GLOBALS['identity_reads'] && !$GLOBALS['hook_calls'] && $single->getData()===$original,'single product uses untouched native quote');
    $original['tag'] = '<test>';
    $response=new Json($original);
    $middleware=new QuoteMiddleware();
    $request=new FakeRequest('quote','POST',$param);
    $returned=$middleware->handle($request,function($r) use ($response) {return $response;});
    ok($returned===$response && $response->getData()['data']['price_total']==='180.00'
        && json_decode($response->getContent(),true)['data']['price_total']==='180.00'
        && strpos($response->getContent(), '\u003Ctest\u003E') !== false
        && $response->headers===['X-Fixture'=>'kept'] && $response->cookies===['synthetic'=>'kept'],
        'middleware updates same JSON response and keeps headers/cookies');
    [$param,$original]=fixture(2);
    $response=new Json($original);
    $middleware->handle(new FakeRequest('other','POST',$param),function()use($response){return $response;});
    ok($response->getData()===$original && !$GLOBALS['hook_calls'],'other route unchanged');
    [$param,$original]=fixture(2); $GLOBALS['app_name']='admin'; $response=new Json($original);
    $middleware->handle(new FakeRequest('quote','POST',$param),function()use($response){return $response;});
    ok($response->getData()===$original && !$GLOBALS['hook_calls'],'non-home app unchanged');
    [$param,$original]=fixture(2); $response=new Json($original,400);
    $middleware->handle(new FakeRequest('quote','POST',$param),function()use($response){return $response;});
    ok($response->getData()===$original && !$GLOBALS['hook_calls'],'HTTP refusal unchanged');
}
