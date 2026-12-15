<?php
/** Isolated native ProductModel quote and grade assignment check for synthetic client 1. */
declare(strict_types=1);
if (PHP_SAPI!=='cli' || count($argv)!==2) { fwrite(STDERR,"Usage: php tests/native_http.php ISOLATED_ROOT\n"); exit(2); }
$root=realpath($argv[1]); $base=rtrim((string)getenv('V10_TEST_BASE'),'/');
if ($root!=='/dev/shm/006idc-public-v10-remediation-20261210/10.7.5'
    || $base!=='http://127.0.0.1:18995' || !is_file($root.'/config.php')
    || !is_file($root.'/config/database.php')) { fwrite(STDERR,"Refusing non-isolated host\n"); exit(2); }
$admin=(string)getenv('V10_TEST_ADMIN_JWT'); $client=(string)getenv('V10_TEST_CLIENT_JWT');
if (substr_count($admin,'.')!==2 || substr_count($client,'.')!==2) { fwrite(STDERR,"Isolated JWTs required\n"); exit(2); }
require $root.'/config.php'; require $root.'/vendor/autoload.php';
$native=require $root.'/config/database.php'; $db=$native['connections']['mysql'];
if (!preg_match('/^v10_public_[A-Za-z0-9_]+$/D',(string)$db['database'])
    || !in_array((string)$db['hostname'],['127.0.0.1','localhost'],true)
    || (string)getenv('V10_TEST_DB_PORT')==='' || (string)$db['hostport']!==(string)getenv('V10_TEST_DB_PORT')) {
    fwrite(STDERR,"Refusing non-isolated database\n"); exit(2);
}
$optionsText=(string)getenv('V10_TEST_PRODUCT_CONFIG_JSON');
$options=$optionsText===''?[]:json_decode($optionsText,true);
if (!is_array($options)) { fwrite(STDERR,"V10_TEST_PRODUCT_CONFIG_JSON must be an object or array\n"); exit(2); }
$request=static function(string $method,string $path,string $jwt,?array $body=null) use($base):array {
    $ch=curl_init($base.$path);
    curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>15,CURLOPT_HTTPHEADER=>[
            'Authorization: Bearer '.$jwt,'Content-Type: application/json','Accept: application/json']]);
    if ($body!==null) curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($body,JSON_THROW_ON_ERROR));
    $raw=curl_exec($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    $json=is_string($raw)?json_decode($raw,true):null;
    if (!is_array($json)) throw new RuntimeException("Invalid JSON at {$method} {$path}, HTTP {$http}");
    return [$http,$json];
};
$ok=static function(array $response,string $label):array {
    [$http,$json]=$response;
    if ($http!==200 || (int)($json['status']??0)!==200) {
        $message=preg_replace('/[\x00-\x1F\x7F]/u',' ',(string)($json['msg']??''));
        throw new RuntimeException("{$label} failed: HTTP {$http}, API ".(int)($json['status']??0).', msg '.mb_substr($message,0,160));
    }
    return (array)($json['data']??[]);
};
$cents=static function($amount):int {
    if (!preg_match('/^([0-9]+)(?:\.([0-9]{1,2}))?$/D',(string)$amount,$m)) throw new RuntimeException('Invalid native money');
    return (int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
};
try {
    $prefix=(string)$db['prefix'];
    if (!preg_match('/^[A-Za-z0-9_]+$/D',$prefix)) throw new RuntimeException('Invalid native DB prefix');
    $pdo=new PDO('mysql:host='.$db['hostname'].';port='.$db['hostport'].';dbname='.$db['database'].';charset='.$db['charset'],
        $db['username'],$db['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>5]);
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    $promoState=static function(string $code) use($pdo,$prefix):array {
        $q=$pdo->prepare('SELECT id,status,single_user_once,exclude_with_client_level,target_client_id FROM '.$prefix.'addon_promo_code WHERE code=?');
        $q->execute([$code]); $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Native synthetic promo was not saved');
        $q=$pdo->prepare('SELECT product_id FROM '.$prefix.'addon_promo_code_product WHERE addon_promo_code_id=? ORDER BY product_id');
        $q->execute([(int)$row['id']]); $products=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        if ((int)$row['status']!==1 || (int)$row['single_user_once']!==1
            || (int)$row['exclude_with_client_level']!==1 || (int)$row['target_client_id']!==1
            || $products!==[3]) throw new RuntimeException('Native synthetic promo flags or product scope differ');
        return ['id'=>(int)$row['id'],'single_user_once'=>1,'exclude_with_client_level'=>1,'products'=>$products];
    };
    $gradePath='/hgeihssx/v1/customer_grade';
    $product=$ok($request('GET','/console/v1/product/3',$client),'native product 3');
    if (empty($product['product']) || (int)($product['product']['id']??0)!==3) throw new RuntimeException('Native product 3 is unavailable');
    if (getenv('V10_TEST_SCENARIO')==='quote_diag') {
        $code=(string)getenv('V10_TEST_PROMO_CODE');
        if (!preg_match('/^[A-Za-z0-9]{9}$/D',$code)) throw new RuntimeException('Existing synthetic promo code required');
        $savedPromo=$promoState($code);
        $assigned=$ok($request('GET',$gradePath.'/client/1',$admin),'existing grade');
        if ((int)($assigned['grade_id']??0)<1) throw new RuntimeException('No existing synthetic grade for diagnostic');
        $quotePath='/console/v1/product/3/config_option';
        $twoPromoOptions=$options; $twoPromoOptions['promo_code']=$code;
        $quotes=[];
        foreach (['one'=>['qty'=>1,'config_options'=>$options],
            'two_plain'=>['qty'=>2,'config_options'=>$options],
            'two_promo'=>['qty'=>2,'config_options'=>$twoPromoOptions]] as $name=>$input) {
            $data=$ok($request('POST',$quotePath,$client,$input),'diagnostic '.$name);
            $quotes[$name]=array_intersect_key($data,array_flip([
                'price','price_total','discount','price_client_level_discount',
                'price_promo_code_discount','price_event_promotion_discount',
            ]));
        }
        $promoDiscount=$cents($quotes['two_promo']['price_promo_code_discount']??'0');
        echo json_encode(['result'=>'diagnostic','grade_id'=>(int)$assigned['grade_id'],
            'product_id'=>3,'saved_promo'=>$savedPromo,'promo_applied'=>$promoDiscount>0,
            'promo_discount_cents'=>$promoDiscount,'quotes'=>$quotes],JSON_THROW_ON_ERROR),"\n";
        exit(0);
    }
    if (getenv('V10_TEST_SCENARIO')==='cart_promo') {
        $code=(string)getenv('V10_TEST_PROMO_CODE');
        if (!preg_match('/^[A-Za-z0-9]{9}$/D',$code)) throw new RuntimeException('Existing synthetic promo code required');
        $savedPromo=$promoState($code);
        $assigned=$ok($request('GET',$gradePath.'/client/1',$admin),'existing grade for promo cart');
        if ((int)($assigned['grade_id']??0)<1) throw new RuntimeException('No existing synthetic grade for promo cart');
        $mixedId=(int)getenv('V10_TEST_MIXED_PRODUCT_ID');
        $mixedOptions=json_decode((string)getenv('V10_TEST_MIXED_CONFIG_JSON'),true);
        if ($mixedId<1 || $mixedId===3 || !is_array($mixedOptions)) {
            throw new RuntimeException('Explicit local mixed product and complete config required');
        }
        $promoOptions=$options; $promoOptions['promo_code']=$code;
        $plain=$ok($request('POST','/console/v1/product/3/config_option',$client,
            ['qty'=>2,'config_options'=>$options]),'plain two-unit parent quote');
        $promoQuote=$ok($request('POST','/console/v1/product/3/config_option',$client,
            ['qty'=>2,'config_options'=>$promoOptions]),'promo two-unit parent quote');
        $mixedQuote=$ok($request('POST','/console/v1/product/'.$mixedId.'/config_option',$client,
            ['qty'=>1,'config_options'=>$mixedOptions]),'promo cart mixed quote');
        $plainGrade=$cents($plain['price_client_level_discount']??'0');
        $gradeDiscount=$cents($promoQuote['price_client_level_discount']??'0');
        $promoDiscount=$cents($promoQuote['price_promo_code_discount']??'0');
        if ($promoDiscount<=0 || $gradeDiscount<=0 || $plainGrade!==2*$gradeDiscount
            || $cents($mixedQuote['price_client_level_discount']??'0')!==0) {
            throw new RuntimeException('Partial native promo and grade quote differs');
        }
        $cart=$ok($request('GET','/console/v1/cart',$client),'promo grade cart before add');
        if (!empty($cart['list'])) throw new RuntimeException('Synthetic client cart must start empty');
        $ok($request('POST','/console/v1/cart',$client,
            ['product_id'=>3,'qty'=>2,'config_options'=>$promoOptions,
                'customfield'=>['promo_code'=>$code]]),'add two first-host promo units');
        $ok($request('POST','/console/v1/cart',$client,
            ['product_id'=>$mixedId,'qty'=>1,'config_options'=>$mixedOptions,
                'customfield'=>[]]),'add mixed unit to promo cart');
        $cart=$ok($request('GET','/console/v1/cart',$client),'promo grade cart');
        $positions=[];$counts=[];
        foreach (($cart['list']??[]) as $position=>$entry) {
            $pid=(int)($entry['product_id']??0);
            if ($pid===3 || $pid===$mixedId) {$positions[]=(int)$position;$counts[$pid]=(int)$entry['qty'];}
        }
        if (count($positions)!==2 || ($counts[3]??0)!==2 || ($counts[$mixedId]??0)!==1) {
            throw new RuntimeException('Promo grade cart positions differ');
        }
        $settled=$ok($request('POST','/console/v1/cart/settle',$client,
            ['positions'=>$positions,'customfield'=>[]]),'native promo grade cart settle');
        $orderId=(int)($settled['order_id']??0);
        if ($orderId<1) throw new RuntimeException('Native promo grade order ID missing');
        $q=$pdo->prepare('SELECT oi.id,oi.host_id,oi.product_id,h.is_sub FROM '.$prefix.'order_item oi JOIN '.$prefix.'host h ON h.id=oi.host_id WHERE oi.order_id=? AND oi.type=? ORDER BY oi.id');
        $q->execute([$orderId,'host']);$hosts=$q->fetchAll(PDO::FETCH_ASSOC);
        $parents=array_values(array_filter($hosts,static function($row){return (int)$row['product_id']===3 && (int)$row['is_sub']===0;}));
        $mixed=array_values(array_filter($hosts,static function($row)use($mixedId){return (int)$row['product_id']===$mixedId && (int)$row['is_sub']===0;}));
        $q=$pdo->prepare('SELECT order_item_id,discount_amount FROM '.$prefix.'addon_six_customer_grade_application WHERE order_id=? ORDER BY order_item_id');
        $q->execute([$orderId]);$apps=$q->fetchAll(PDO::FETCH_ASSOC);
        $q=$pdo->prepare('SELECT host_id FROM '.$prefix.'order_item WHERE order_id=? AND type=?');
        $q->execute([$orderId,'addon_promo_code']);$promoItems=$q->fetchAll(PDO::FETCH_ASSOC);
        $q=$pdo->prepare('SELECT amount,amount_unpaid,status,client_id FROM '.$prefix.'order WHERE id=?');
        $q->execute([$orderId]);$order=$q->fetch(PDO::FETCH_ASSOC)?:[];
        $expectedTotal=$cents($promoQuote['price_total']??'0')+$cents($mixedQuote['price_total']??'0');
        if (count($parents)!==2 || count($mixed)!==1 || count($apps)!==1
            || (int)$apps[0]['order_item_id']!==(int)$parents[1]['id']
            || $cents($apps[0]['discount_amount'])!==$gradeDiscount
            || count($promoItems)!==1 || (int)$promoItems[0]['host_id']!==(int)$parents[0]['host_id']
            || (int)($order['client_id']??0)!==1 || ($order['status']??'')!=='Unpaid'
            || $cents($order['amount']??'0')!==$expectedTotal
            || $cents($order['amount_unpaid']??'0')!==$expectedTotal) {
            throw new RuntimeException('Native promo/grade order attribution or payable amount differs from quote');
        }
        echo json_encode(['result'=>'pass','scenario'=>'cart_promo','order_id'=>$orderId,
            'saved_promo'=>$savedPromo,'parent_hosts'=>count($parents),'mixed_hosts'=>count($mixed),
            'promo_discount_cents'=>$promoDiscount,'grade_discount_cents'=>$gradeDiscount,
            'order_total_cents'=>$expectedTotal],JSON_THROW_ON_ERROR),"\n";
        exit(0);
    }
    if (getenv('V10_TEST_SCENARIO')==='cart_plain') {
        $assigned=$ok($request('GET',$gradePath.'/client/1',$admin),'existing grade');
        if ((int)($assigned['grade_id']??0)<1) throw new RuntimeException('No existing synthetic grade for cart');
        $mixedId=(int)getenv('V10_TEST_MIXED_PRODUCT_ID');
        $mixedOptions=json_decode((string)getenv('V10_TEST_MIXED_CONFIG_JSON'),true);
        if ($mixedId<1 || $mixedId===3 || !is_array($mixedOptions)) {
            throw new RuntimeException('Explicit local mixed product and cycle options required');
        }
        $parentQuote=$ok($request('POST','/console/v1/product/3/config_option',$client,
            ['qty'=>2,'config_options'=>$options]),'plain parent quote');
        $mixedQuote=$ok($request('POST','/console/v1/product/'.$mixedId.'/config_option',$client,
            ['qty'=>1,'config_options'=>$mixedOptions]),'plain mixed quote');
        $expectedGrade=$cents($parentQuote['price_client_level_discount']??'0');
        if ($expectedGrade<=0 || $cents($mixedQuote['price_client_level_discount']??'0')!==0) {
            throw new RuntimeException('Plain parent/mixed grade quote differs');
        }
        $cart=$ok($request('GET','/console/v1/cart',$client),'plain grade cart');
        if (!empty($cart['list'])) throw new RuntimeException('Synthetic client cart must start empty');
        $ok($request('POST','/console/v1/cart',$client,
            ['product_id'=>3,'qty'=>2,'config_options'=>$options,'customfield'=>[]]),'add plain parent units');
        $ok($request('POST','/console/v1/cart',$client,
            ['product_id'=>$mixedId,'qty'=>1,'config_options'=>$mixedOptions,'customfield'=>[]]),'add plain mixed item');
        $cart=$ok($request('GET','/console/v1/cart',$client),'plain mixed cart');
        $positions=[];$counts=[];
        foreach (($cart['list']??[]) as $position=>$entry) {
            $pid=(int)($entry['product_id']??0);
            if ($pid===3 || $pid===$mixedId) {$positions[]=(int)$position;$counts[$pid]=(int)$entry['qty'];}
        }
        if (count($positions)!==2 || ($counts[3]??0)!==2 || ($counts[$mixedId]??0)!==1) {
            throw new RuntimeException('Plain mixed cart positions differ');
        }
        $settled=$ok($request('POST','/console/v1/cart/settle',$client,
            ['positions'=>$positions,'customfield'=>[]]),'plain native cart settle');
        $orderId=(int)($settled['order_id']??0);
        if ($orderId<1) throw new RuntimeException('Plain native order ID missing');
        $q=$pdo->prepare('SELECT id,host_id,product_id FROM '.$prefix.'order_item WHERE order_id=? AND type=? ORDER BY id');
        $q->execute([$orderId,'host']);$hosts=$q->fetchAll(PDO::FETCH_ASSOC);
        $parentHosts=array_values(array_filter($hosts,static function($row){return (int)$row['product_id']===3;}));
        $mixedHosts=array_values(array_filter($hosts,static function($row)use($mixedId){return (int)$row['product_id']===$mixedId;}));
        $q=$pdo->prepare('SELECT order_item_id,discount_amount FROM '.$prefix.'addon_six_customer_grade_application WHERE order_id=? ORDER BY order_item_id');
        $q->execute([$orderId]);$apps=$q->fetchAll(PDO::FETCH_ASSOC);
        $appIds=array_map('intval',array_column($apps,'order_item_id'));
        $parentIds=array_map('intval',array_column($parentHosts,'id'));
        $appTotal=array_sum(array_map(static function($row)use($cents){return $cents($row['discount_amount']);},$apps));
        $q=$pdo->prepare('SELECT amount,status,client_id FROM '.$prefix.'order WHERE id=?');
        $q->execute([$orderId]);$order=$q->fetch(PDO::FETCH_ASSOC)?:[];
        $expectedTotal=$cents($parentQuote['price_total']??'0')+$cents($mixedQuote['price_total']??'0');
        if (count($parentHosts)!==2 || count($mixedHosts)!==1
            || count($apps)!==2 || $appIds!==$parentIds || $appTotal!==$expectedGrade
            || (int)($order['client_id']??0)!==1 || ($order['status']??'')!=='Unpaid'
            || $cents($order['amount']??'0')!==$expectedTotal) {
            throw new RuntimeException('Plain native parent/mixed grade order differs from quote');
        }
        echo json_encode(['result'=>'pass','scenario'=>'cart_plain','order_id'=>$orderId,
            'parent_hosts'=>count($parentHosts),
            'mixed_hosts'=>count($mixedHosts),'grade_application_cents'=>$appTotal,
            'order_total_cents'=>$expectedTotal],JSON_THROW_ON_ERROR),"\n";
        exit(0);
    }
    $beforeGrant=$ok($request('GET',$gradePath.'/client/1',$admin),'before grade');
    if ((int)($beforeGrant['grade_id']??-1)!==0) throw new RuntimeException('Synthetic client 1 already has a grade');
    $quotePath='/console/v1/product/3/config_option';
    $quoteInput=['qty'=>1,'config_options'=>$options];
    $before=$ok($request('POST',$quotePath,$client,$quoteInput),'native quote before grade');
    $beforeTotal=$cents($before['price_total']??'');
    if ($beforeTotal<=0) throw new RuntimeException('Product 3 native quote is not positive');
    $create=$ok($request('POST',$gradePath.'/grade',$admin,[
        'name'=>'native-http-grade-'.bin2hex(random_bytes(4)),'status'=>1,
        'products'=>[['product_id'=>3,'discount_percent'=>'10.00']],
    ]),'create grade');
    $gradeId=(int)($create['id']??0); if ($gradeId<1) throw new RuntimeException('Created grade ID missing');
    $assigned=$ok($request('PUT',$gradePath.'/client/1',$admin,['grade_id'=>$gradeId]),'assign grade');
    if ((int)($assigned['grade_id']??0)!==$gradeId) throw new RuntimeException('Assignment response mismatch');
    $readback=$ok($request('GET',$gradePath.'/client/1',$admin),'grade readback');
    if ((int)($readback['grade_id']??0)!==$gradeId) throw new RuntimeException('Saved assignment not readable');
    $after=$ok($request('POST',$quotePath,$client,$quoteInput),'native quote after grade');
    $afterTotal=$cents($after['price_total']??''); $discount=$cents($after['price_client_level_discount']??'0.00');
    if ($discount<=0 || $afterTotal>=$beforeTotal) throw new RuntimeException('Native ProductModel quote did not apply grade discount');
    // Native PromoCode has a one-use, first-host exclusion. Remaining units keep this grade.
    $promo='Aa'.str_pad((string)random_int(0,9999999),7,'0',STR_PAD_LEFT);
    $ok($request('POST','/hgeihssx/v1/promo_code',$admin,[
        'code'=>$promo,'type'=>'percent','value'=>10,'client_type'=>'all','target_client_id'=>1,
        'allow_new'=>1,'client_level'=>[],'start_time'=>time()-60,'end_time'=>time()+86400,
        'max_times'=>0,'single_user_once'=>1,'upgrade'=>0,'host_upgrade'=>0,'renew'=>0,
        'loop'=>0,'cycle_limit'=>0,'cycle'=>[],'flow_packet'=>0,'notes'=>'isolated grade acceptance',
        'products'=>[3],'need_products'=>[],'on_demand_to_recurring_prepayment'=>0,
        'exclude_with_client_level'=>1,
    ]),'create native first-host promo');
    $promoState($promo);
    $twoInput=['qty'=>2,'config_options'=>$options];
    $twoPlain=$ok($request('POST',$quotePath,$client,$twoInput),'native two-unit quote');
    $twoPromoOptions=$options; $twoPromoOptions['promo_code']=$promo;
    $twoPromo=$ok($request('POST',$quotePath,$client,['qty'=>2,'config_options'=>$twoPromoOptions]),'native two-unit promo quote');
    $plainGrade=$cents($twoPlain['price_client_level_discount']??'0');
    $partialGrade=$cents($twoPromo['price_client_level_discount']??'0');
    $promoDiscount=$cents($twoPromo['price_promo_code_discount']??'0');
    if ($promoDiscount<=0) throw new RuntimeException('Native promo did not apply; partial-grade result is not evidence');
    if ($plainGrade!==2*$discount || $partialGrade!==$discount) {
        throw new RuntimeException('Native first-host promo did not leave grade on the remaining unit');
    }
    $nativeOrderId=0; $appliedToSecond=false;
    if (getenv('V10_TEST_MIXED_PRODUCT_ID')!=='') {
        $mixedId=(int)getenv('V10_TEST_MIXED_PRODUCT_ID');
        $mixedOptions=json_decode((string)getenv('V10_TEST_MIXED_CONFIG_JSON'),true);
        if ($mixedId<1 || $mixedId===3 || !is_array($mixedOptions)) {
            throw new RuntimeException('Explicit local mixed product ID and cycle options required');
        }
        $cart=$ok($request('GET','/console/v1/cart',$client),'grade synthetic cart');
        if (!empty($cart['list'])) throw new RuntimeException('Grade synthetic cart must start empty');
        $ok($request('POST','/console/v1/cart',$client,[
            'product_id'=>3,'qty'=>2,'config_options'=>$twoPromoOptions,
            'customfield'=>['promo_code'=>$promo],
        ]),'add two promo parent units');
        $ok($request('POST','/console/v1/cart',$client,[
            'product_id'=>$mixedId,'qty'=>1,'config_options'=>$mixedOptions,'customfield'=>[],
        ]),'add ungraded mixed product');
        $cart=$ok($request('GET','/console/v1/cart',$client),'native mixed grade cart');
        $positions=[];$cartCounts=[];
        foreach (($cart['list']??[]) as $position=>$entry) {
            $pid=(int)($entry['product_id']??0);
            if ($pid===3 || $pid===$mixedId) {
                $positions[]=(int)$position;$cartCounts[$pid]=(int)$entry['qty'];
            }
        }
        if (count($positions)!==2 || ($cartCounts[3]??0)!==2 || ($cartCounts[$mixedId]??0)!==1) {
            throw new RuntimeException('Native grade cart positions differ');
        }
        $settled=$ok($request('POST','/console/v1/cart/settle',$client,[
            'positions'=>$positions,'customfield'=>[],
        ]),'native mixed grade settlement');
        $nativeOrderId=(int)($settled['order_id']??0);
        if ($nativeOrderId<1) throw new RuntimeException('Native grade order ID missing');
        $query=static function(string $sql,array $params=[])use($pdo):array {
            $q=$pdo->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);
        };
        $hosts=$query('SELECT id,host_id,product_id FROM '.$prefix.'order_item WHERE order_id=? AND type=? ORDER BY id',[$nativeOrderId,'host']);
        $parentHosts=array_values(array_filter($hosts,static function($row){return (int)$row['product_id']===3;}));
        $mixedHosts=array_values(array_filter($hosts,static function($row)use($mixedId){return (int)$row['product_id']===$mixedId;}));
        $apps=$query('SELECT order_item_id,discount_amount FROM '.$prefix.'addon_six_customer_grade_application WHERE order_id=?',[$nativeOrderId]);
        $promoItems=$query('SELECT host_id FROM '.$prefix.'order_item WHERE order_id=? AND type=?',[$nativeOrderId,'addon_promo_code']);
        if (count($parentHosts)!==2 || count($mixedHosts)!==1
            || count($apps)!==1 || (int)$apps[0]['order_item_id']!==(int)$parentHosts[1]['id']
            || $cents($apps[0]['discount_amount'])!==$discount || count($promoItems)!==1
            || (int)$promoItems[0]['host_id']!==(int)$parentHosts[0]['host_id']) {
            throw new RuntimeException('Native order did not assign promo first host and grade second host');
        }
        $appliedToSecond=true;
    }
    echo json_encode(['result'=>'pass','grade_id'=>$gradeId,'product_id'=>3,
        'quote_before_cents'=>$beforeTotal,'quote_after_cents'=>$afterTotal,
        'native_grade_discount_cents'=>$discount,'promo_discount_cents'=>$promoDiscount,
        'two_unit_plain_grade_cents'=>$plainGrade,'two_unit_promo_grade_cents'=>$partialGrade,
        'native_order_id'=>$nativeOrderId,'applied_to_second_host'=>$appliedToSecond],JSON_THROW_ON_ERROR),"\n";
} catch(Throwable $e) {
    fwrite(STDERR,"native grade HTTP check failed: ".$e->getMessage()."\n"); exit(1);
}
