<?php
/** In-memory contract probes for native quote totals; no database or mail. */
namespace think\facade {
    final class Db {
        public static $competing = '';
        public static $status = 1;
        public static $fixed = false;
        public static function transaction($callback) { return $callback(); }
        public static function name($name) { return new Query($name); }
    }
    final class Query {
        private $name; private $providers=[]; private $productId=0; private $clientId=0; private $group=false;
        public function __construct($name) { $this->name=$name; }
        public function lock($enabled) { return $this; }
        public function whereRaw($sql,$params=[]) { return $this; }
        public function column($key) { return [2]; }
        public function update($values) {
            if ($this->name!=='addon_six_customer_grade' || array_diff(array_keys($values),['status','update_time'])) {
                throw new \RuntimeException('status switch must not overwrite the grade');
            }
            Db::$status = $values['status'];
        }
        public function alias($x) { return $this; }
        public function join($x,$on=null) { if(strpos($x,'grade_group')!==false)$this->group=true;return $this; }
        public function field($x) { return $this; }
        public function where($key,$op,$value=null) {
            if ($this->name==='plugin' && $key==='name') $this->providers=[$op];
            if($key==='a.client_id') $this->clientId=(int)($value??$op);
            if($key==='p.product_id'||$key==='p.group_id'||(in_array($this->name,['product','product_group'],true)&&$key==='id')) $this->productId=(int)($value??$op);
            return $this;
        }
        public function whereIn($key,$value) {
            if ($this->name==='plugin' && $key==='name') $this->providers=$value;
            return $this;
        }
        public function count() { return 0; }
        public function value($field) {
            return $this->name==='plugin' && in_array(Db::$competing,$this->providers,true) ? Db::$competing : null;
        }
        public function find() {
            if ($this->name==='addon_six_customer_grade') return ['id'=>5,'status'=>Db::$status];
            if ($this->name==='product' && $this->productId===3)return ['id'=>3,'product_id'=>0,'product_group_id'=>2];
            if ($this->name==='product_group' && $this->productId===2)return ['id'=>2,'parent_id'=>1];
            return $this->name==='addon_six_customer_grade_client' && $this->productId===2 && !$this->group
                ? ['grade_id'=>5,'name'=>'Gold','discount_percent'=>$this->clientId===9 ? '5' : '10','discount_type'=>Db::$fixed?'fixed':'percent','fixed_discount'=>'12.34']
                : ($this->name==='addon_six_customer_grade_client'&&$this->productId===2&&$this->group?['grade_id'=>5,'name'=>'Gold','discount_percent'=>'5','discount_type'=>'percent','fixed_discount'=>'0']:null);
        }
    }
}
namespace app\common\model {
    final class ProductModel {
        public static function whereIn($field,$ids) { return new \think\facade\Query('product'); }
        public static $moduleDiscountCouponExclusion = false;
        public function productCalculatePrice($p) {
            $qty=(int)$p['qty'];
            $quote=\addon\six_customer_grade\service\Grades::quote([
                'client_id'=>7,'product_id'=>(int)$p['product_id'],'scene'=>'host','amount'=>100]);
            $unit=$quote['status']===200 ? $quote['data']['discount'] : '0';
            if (self::$moduleDiscountCouponExclusion && (int)$p['product_id']===2 && $qty===2) {
                $hasCoupon=!empty($p['config_options']['promo_code']);
                return ['status'=>200,'data'=>[
                    'price'=>'200.00',
                    'discount'=>$hasCoupon ? '0.00' : $unit,
                    'price_client_level_discount'=>$hasCoupon ? '0.00' : '20.00',
                    'price_promo_code_discount'=>$hasCoupon ? '10.00' : '0.00',
                    'price_total'=>$hasCoupon ? '190.00' : '180.00',
                    'discount_order_price'=>'100.00','duration'=>2592000,'sub_host'=>[],
                ]];
            }
            $gradeTotal=\think\facade\Db::$fixed ? bcmul($unit,(string)$qty,2) : ($qty===2 ? '10' : $unit);
            return ['status'=>200,'data'=>['price'=>(string)(100*$qty),'discount'=>$unit,
                'price_client_level_discount'=>$gradeTotal,
                'price_total'=>(string)(100*$qty-(float)$gradeTotal)]];
        }
    }
}
namespace addon\six_customer_grade\service {
    final class AutoGrade { public static function policy(): array { return ['renew_enabled'=>0]; } }
}
namespace {
    function get_client_id() { return 7; }
    function hook($name,$param) {
        if ($name!=='apply_promo_code') throw new \RuntimeException('unexpected hook '.$name);
        if ($param['product_id']!==2 || !in_array($param['qty'],[1,2],true)
            || $param['promo_code']!=='SYNTHETIC' || $param['price']!=='100.00'
            || $param['duration']!==2592000) throw new \RuntimeException('coupon evidence mismatch');
        return [['status'=>200,'data'=>[
            'discount'=>'10.00','id'=>1,'exclude_with_client_level'=>1,
        ]]];
    }
    function app($key) { return new class { public function getName() { return 'home'; } }; }
    function request() { return new class { public function param($key) { return null; } }; }
    require __DIR__.'/../public/plugins/addon/six_customer_grade/service/Grades.php';
    require __DIR__.'/../public/plugins/addon/six_customer_grade/service/Quote.php';
    $grade='addon\\six_customer_grade\\service\\Grades';
    // Fixture product 2 is no longer for sale. Disabling must still work.
    if ($grade::save(['status'=>0],5)['status']!==200 || \think\facade\Db::$status!==0
        || $grade::save(['status'=>1],5)['status']!==400 || \think\facade\Db::$status!==0) {
        throw new \RuntimeException('inactive product must only block reactivation');
    }
    // A native pricing hook can quote a group member other than the caller.
    $member=['client_id'=>9,'product_id'=>2,'scene'=>'host','amount'=>'20.00'];
    $q=$grade::quote($member);
    if (($q['data']['discount']??null)!=='1.00') throw new \RuntimeException('wrong member discount');
    foreach (['renew','upgrade'] as $scene) {
        if ($grade::quote(['scene'=>$scene]+$member)['status']===200) throw new \RuntimeException('unexpected scene');
    }
    if ($grade::quote(['client_id'=>0]+$member)['status']===200) throw new \RuntimeException('missing customer');
    echo 'PASS native quote uses the specified customer'.PHP_EOL;
    \think\facade\Db::$fixed=true;
    if (($grade::quote($member)['data']['discount']??null)!=='12.34'
        || ($grade::quote(['amount'=>'5.00']+$member)['data']['discount']??null)!=='5.00')
        throw new \RuntimeException('fixed discount must cap at actual order amount');
    $fixedCart=$grade::before(['client_id'=>7,'cart'=>[['product_id'=>2,'qty'=>2,'price'=>'100','config_options'=>[],'sub_host'=>[]]]]);
    if(($fixedCart['status']??0)!==200)throw new \RuntimeException('fixed discount two-unit checkout failed '.json_encode($fixedCart));
    \think\facade\Db::$fixed=false;
    echo 'PASS fixed amount quote and price cap'.PHP_EOL;
    if(($grade::quote(['client_id'=>7,'product_id'=>3,'scene'=>'host','amount'=>'100.00'])['data']['discount']??null)!=='5.00')throw new \RuntimeException('group policy must apply');
    echo 'PASS group fallback'.PHP_EOL;
    $base=['qty'=>1,'price'=>'100','config_options'=>[],'sub_host'=>[['price'=>'10']]];
    foreach (['no_grade'=>[['product_id'=>1]+$base],
        'grade_subhost'=>[['product_id'=>2]+$base],
        'grade_partial'=>[['product_id'=>2,'qty'=>2,'price'=>'100','config_options'=>[],'sub_host'=>[]]],
        'mixed_cart'=>[['product_id'=>1]+$base,['product_id'=>2]+$base]] as $label=>$cart) {
        $result=$grade::before(['client_id'=>7,'cart'=>$cart]);
        if($result['status']!==200) throw new \RuntimeException($label.': '.($result['msg']??'failed'));
        echo 'PASS '.$label.PHP_EOL;
    }
    $oversized=['qty'=>1001,'price'=>'100','config_options'=>[],'sub_host'=>[]];
    $result=$grade::before(['client_id'=>7,'cart'=>[['product_id'=>2]+$oversized]]);
    if (($result['status']??0)!==400 || strpos($result['msg']??'', '1000')===false) {
        throw new \RuntimeException('eligible grade quantity above 1000 must fail clearly');
    }
    $result=$grade::before(['client_id'=>7,'cart'=>[['product_id'=>1]+$oversized]]);
    if (($result['status']??0)!==200) {
        throw new \RuntimeException('ordinary product quantity above grade limit must remain available');
    }
    echo 'PASS oversized grade quantity fails clearly'.PHP_EOL;
    \app\common\model\ProductModel::$moduleDiscountCouponExclusion=true;
    $entry=['product_id'=>2,'qty'=>2,'price'=>'100.00','sub_host'=>[],
        'config_options'=>['promo_code'=>'SYNTHETIC','customfield'=>['promo_code'=>'SYNTHETIC']],
        'customfield'=>['promo_code'=>'SYNTHETIC']];
    $result=$grade::before(['client_id'=>7,'cart'=>[$entry]]);
    if (($result['status']??0)!==200) throw new \RuntimeException('module-captured once coupon: '.($result['msg']??'failed'));
    $property=(new \ReflectionClass($grade))->getProperty('pending');
    if (PHP_VERSION_ID < 80100) $property->setAccessible(true);
    $pending=$property->getValue();
    $cents=array_column($pending['items']??[],'cents');
    if ($cents!==[0,1000]) throw new \RuntimeException('module-captured once coupon cents: '.json_encode($cents));
    echo 'PASS module-captured once coupon keeps first coupon and second grade'.PHP_EOL;
    \think\facade\Db::$competing='SixClientLevel';
    if ($grade::quote(['client_id'=>7,'product_id'=>2,'scene'=>'host','amount'=>'100'])['status']!==200) {
        throw new \RuntimeException('retired identity must not disable the native grade hook');
    }
    echo 'PASS retired identity does not suppress this grade'.PHP_EOL;
    \think\facade\Db::$competing='IdcsmartClientLevel';
    $yielded=$grade::quote(['client_id'=>7,'product_id'=>2,'scene'=>'host','amount'=>'100']);
    if ($yielded['status']!==400 || ($yielded['msg']??'')!=='not applicable') {
        throw new \RuntimeException('competing grade quote must yield');
    }
    $result=$grade::before(['client_id'=>7,'cart'=>[['product_id'=>2]+$base]]);
    if ($result['status']!==200 || $property->getValue()!==null) {
        throw new \RuntimeException('competing grade must not veto checkout or retain pending adjustment');
    }
    echo 'PASS re-enabled competing grade yields without blocking checkout'.PHP_EOL;
}
