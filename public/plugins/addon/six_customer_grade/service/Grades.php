<?php
namespace addon\six_customer_grade\service;

use app\common\model\OrderModel;
use app\common\model\ProductModel;
use think\facade\Db;

final class Grades
{
    private static $pending = null;
    private static $capturing = false;
    private static $capturedQuotes = [];

    public static function requireSingleProvider(): void
    {
        if (self::competingProvider() !== '') {
            throw new \RuntimeException('请先停用另一用户等级插件，再启用本插件');
        }
    }

    private static function competingProvider(): string
    {
        // Other plugins may share the hook. Only V10's grade provider is exclusive.
        return (string) Db::name('plugin')->where('module','addon')->where('status',1)
            ->where('name','IdcsmartClientLevel')->value('name');
    }

    private static function failure(string $msg): array
    {
        return ['status'=>400, 'msg'=>$msg];
    }

    public static function listing(): array
    {
        $grades = Db::name('addon_six_customer_grade')->order('id','desc')->select()->toArray();
        $products = $grades ? Db::name('addon_six_customer_grade_product')
            ->whereIn('grade_id',array_column($grades,'id'))
            ->field('grade_id,product_id,discount_percent,discount_type,fixed_discount')
            ->order('product_id','asc')->select()->toArray() : [];
        $names = $products ? Db::name('product')->whereIn('id', array_unique(array_column($products, 'product_id')))
            ->column('name', 'id') : [];
        $byGrade = [];
        foreach ($products as $product) {
            $gradeId = (int)$product['grade_id'];
            $product['product_name'] = $names[(int)$product['product_id']] ?? '';
            unset($product['grade_id']);
            $byGrade[$gradeId][] = $product;
        }
        $groupRules = $grades ? Db::name('addon_six_customer_grade_group')->whereIn('grade_id',array_column($grades,'id'))->select()->toArray() : [];
        $groupsByGrade=[];
        foreach($groupRules as $rule) { $gid=(int)$rule['grade_id'];unset($rule['grade_id']);$groupsByGrade[$gid][]=$rule; }
        foreach ($grades as &$grade) {
            $grade['products'] = $byGrade[(int)$grade['id']] ?? [];
            $grade['group_rules'] = $groupsByGrade[(int)$grade['id']] ?? [];
        }
        unset($grade);
        return ['status'=>200,'msg'=>'success','data'=>[
            'list'=>$grades, 'competing_provider'=>self::competingProvider(),
        ]];
    }

    private static function changeStatus(int $id, int $status): array
    {
        return Db::transaction(function () use ($id, $status) {
            $grade = Db::name('addon_six_customer_grade')->where('id',$id)->lock(true)->find();
            if (!$grade) return self::failure('等级不存在');
            if ($status === 1) {
                if (self::competingProvider() !== '') return self::failure('请先停用另一客户等级折扣提供者');
                $ids = Db::name('addon_six_customer_grade_product')->where('grade_id',$id)->column('product_id');
                if (!$ids && !Db::name('addon_six_customer_grade_group')->where('grade_id',$id)->count()) return self::failure('启用的等级必须指定商品或分组');
                if (ProductModel::whereIn('id',$ids)->where('hidden',0)->where('product_id',0)->count() !== count($ids)) {
                    return self::failure('请先移除已隐藏、已删除或不可独立销售的商品');
                }
            }
            Db::name('addon_six_customer_grade')->where('id',$id)->update(['status'=>$status,'update_time'=>time()]);
            return ['status'=>200,'msg'=>'success','data'=>['id'=>$id]];
        });
    }

    public static function save(array $input, int $id = 0): array
    {
        $name = trim((string)($input['name'] ?? ''));
        $color = (string)($input['color'] ?? '#2374c6');
        $remark = trim((string)($input['remark'] ?? ''));
        $status = $input['status'] ?? null;
        if ($id > 0 && !array_key_exists('products',$input) && !array_key_exists('name',$input)
            && in_array($status,[0,1,'0','1'],true)) {
            return self::changeStatus($id, (int)$status);
        }
        $products = $input['products'] ?? null;
        $groupInput = $input['group_rules'] ?? [];
        if ($name === '' || mb_strlen($name) > 100 || !preg_match('/^#[0-9a-fA-F]{6}$/D',$color)
            || mb_strlen($remark)>200 || !in_array($status,[0,1,'0','1'],true)
            || !is_array($products) || count($products) > 500 || !is_array($groupInput) || count($groupInput)>100) {
            return self::failure('等级名称、状态或商品折扣格式无效');
        }
        $rows = [];
        foreach ($products as $product) {
            if (!is_array($product)) return self::failure('商品折扣格式无效');
            $kind=(string)($product['discount_type']??'percent');
            $fixed=(string)($product['fixed_discount']??'0');
            if (!is_array($product) || !ctype_digit((string)($product['product_id'] ?? ''))
                || !in_array($kind,['percent','fixed'],true)
                || ($kind==='percent' && !preg_match('/^(?:[1-9]?[0-9](?:\.[0-9]{1,2})?|99(?:\.0{1,2})?)$/D',(string)($product['discount_percent'] ?? '')))
                || ($kind==='fixed' && (!preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D',$fixed)||bccomp($fixed,'0',2)<=0))) {
                return self::failure('商品 ID 或减免比例无效');
            }
            $pid = (int)$product['product_id'];
            $percent = (string)($product['discount_percent']??'0');
            if ($pid <= 0 || ($kind==='percent' && ((float)$percent <= 0 || (float)$percent >= 100)) || isset($rows[$pid])) {
                return self::failure('商品 ID 重复或减免比例越界');
            }
            $existing = ProductModel::where('id',$pid)->where('hidden',0)->find();
            if (!$existing || !empty($existing['product_id'])) {
                return self::failure('商品不存在、已隐藏或不是独立可售商品');
            }
            $rows[$pid] = ['product_id'=>$pid,'discount_percent'=>$kind==='fixed'?'0':$percent,'discount_type'=>$kind,'fixed_discount'=>$kind==='fixed'?$fixed:'0'];
        }
        $groupRows=[];
        foreach($groupInput as $rule) {
            if(!is_array($rule)||!ctype_digit((string)($rule['group_id']??'')))return self::failure('分组规则格式无效');
            $gid=(int)($rule['group_id']??0);$kind=(string)($rule['discount_type']??'percent');$percent=(string)($rule['discount_percent']??'0');$fixed=(string)($rule['fixed_discount']??'0');
            if($gid<=0||isset($groupRows[$gid])||!in_array($kind,['percent','fixed'],true)
                || ($kind==='percent'&&(!preg_match('/^[0-9]{1,2}(?:\.[0-9]{1,2})?$/D',$percent)||bccomp($percent,'0',2)<=0||bccomp($percent,'100',2)>=0))
                || ($kind==='fixed'&&(!preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D',$fixed)||bccomp($fixed,'0',2)<=0)))return self::failure('分组折扣无效或重复');
            $group=Db::name('product_group')->where('id',$gid)->where('hidden',0)->find();
            if(!$group||(int)$group['parent_id']<=0)return self::failure('商品分组不存在或已隐藏');
            $groupRows[$gid]=['group_id'=>$gid,'discount_type'=>$kind,'discount_percent'=>$kind==='fixed'?'0':$percent,'fixed_discount'=>$kind==='fixed'?$fixed:'0'];
        }
        if ((int)$status === 1) {
            if (!$rows&&!$groupRows) return self::failure('启用的等级必须指定商品或分组');
            try { self::requireSingleProvider(); }
            catch (\RuntimeException $e) { return self::failure('请先停用另一客户等级折扣提供者'); }
        }
        Db::startTrans();
        try {
            $now = time();
            if ($id) {
                if (!Db::name('addon_six_customer_grade')->where('id',$id)->lock(true)->find()) {
                    Db::rollback(); return self::failure('等级不存在');
                }
                Db::name('addon_six_customer_grade')->where('id',$id)
                    ->update(['name'=>$name,'color'=>$color,'remark'=>$remark,'status'=>(int)$status,'update_time'=>$now]);
                Db::name('addon_six_customer_grade_product')->where('grade_id',$id)->delete();
                Db::name('addon_six_customer_grade_group')->where('grade_id',$id)->delete();
            } else {
                $id = (int)Db::name('addon_six_customer_grade')->insertGetId([
                    'name'=>$name,'color'=>$color,'remark'=>$remark,'status'=>(int)$status,'create_time'=>$now,'update_time'=>$now]);
            }
            foreach ($rows as $row) Db::name('addon_six_customer_grade_product')
                ->insert(['grade_id'=>$id] + $row);
            foreach ($groupRows as $row) Db::name('addon_six_customer_grade_group')->insert(['grade_id'=>$id]+$row);
            Db::commit();
            return ['status'=>200,'msg'=>'success','data'=>['id'=>$id]];
        } catch (\Throwable $e) {
            Db::rollback();
            return self::failure('保存等级失败');
        }
    }

    public static function client(int $clientId): array
    {
        if ($clientId <= 0 || !Db::name('client')->where('id',$clientId)->find()) {
            return self::failure('客户不存在');
        }
        $grant = Db::name('addon_six_customer_grade_client')->where('client_id',$clientId)->find();
        if ($grant && (int)$grant['expires_at']>0 && (int)$grant['expires_at']<=time()) $grant=null;
        $grade = $grant ? Db::name('addon_six_customer_grade')->where('id',$grant['grade_id'])->find() : null;
        return ['status'=>200,'msg'=>'success','data'=>[
            'client_id'=>$clientId,'grade_id'=>$grade ? (int)$grade['id'] : 0,
            'grade_name'=>$grade['name'] ?? '',
            'color'=>$grade['color']??'#2374c6','status'=>$grade?(int)$grade['status']:0,
            'source'=>$grant['source']??'', 'expires_at'=>(int)($grant['expires_at']??0),
        ]];
    }
    public static function memberIds(int $gradeId,int $page): array
    {
        if ($gradeId<=0||!Db::name('addon_six_customer_grade')->where('id',$gradeId)->find())return self::failure('等级不存在');
        $query=Db::name('addon_six_customer_grade_client')->where('grade_id',$gradeId)
            ->whereRaw('(expires_at=0 OR expires_at>?)',[time()]);
        $count=(int)$query->count();
        $ids=Db::name('addon_six_customer_grade_client')->where('grade_id',$gradeId)
            ->whereRaw('(expires_at=0 OR expires_at>?)',[time()])->order('client_id','asc')->page(max(1,min(10000,$page)),50)->column('client_id');
        return ['status'=>200,'msg'=>'success','data'=>['ids'=>array_map('intval',$ids),'has_more'=>$page*50<$count,'page'=>$page]];
    }

    public static function grant(int $clientId, int $gradeId): array
    {
        try { self::requireSingleProvider(); }
        catch (\RuntimeException $e) { return self::failure('请先停用另一客户等级折扣提供者'); }
        if ($clientId <= 0 || $gradeId <= 0 || !Db::name('client')->where('id',$clientId)->find()
            || !Db::name('addon_six_customer_grade')->where('id',$gradeId)->where('status',1)->find()) {
            return self::failure('客户或启用中的等级不存在');
        }
        $now = time();
        $days=AutoGrade::policy()['valid_days'];
        $expires=$days>0?$now+$days*86400:0;
        Db::execute('INSERT INTO '.Schema::table('addon_six_customer_grade_client').' (`client_id`,`grade_id`,`update_time`,`source`,`expires_at`) VALUES (?,?,?,\'manual\',?) ON DUPLICATE KEY UPDATE `grade_id`=VALUES(`grade_id`),`update_time`=VALUES(`update_time`),`source`=\'manual\',`expires_at`=VALUES(`expires_at`)', [$clientId,$gradeId,$now,$expires]);
        Db::name('addon_six_customer_grade_auto_block')->where('client_id',$clientId)->delete();
        if (AutoGrade::policy()['renew_enabled']) AutoGrade::syncClientRenew($clientId);
        return ['status'=>200,'msg'=>'success','data'=>['client_id'=>$clientId,'grade_id'=>$gradeId]];
    }

    public static function revoke(int $clientId): array
    {
        if ($clientId <= 0 || !Db::name('client')->where('id',$clientId)->find()) {
            return self::failure('客户不存在');
        }
        Db::name('addon_six_customer_grade_client')->where('client_id',$clientId)->delete();
        Db::execute('INSERT IGNORE INTO '.Schema::table('addon_six_customer_grade_auto_block').' (client_id) VALUES (?)',[$clientId]);
        if (AutoGrade::policy()['renew_enabled']) AutoGrade::syncClientRenew($clientId);
        return ['status'=>200,'msg'=>'success','data'=>['client_id'=>$clientId,'grade_id'=>0]];
    }

    public static function batchClients(array $ids, int $gradeId): array
    {
        if ($gradeId<0 || !$ids || count($ids)>100 || count($ids)!==count(array_unique($ids))) return self::failure('请选取 1 至 100 位不重复客户');
        foreach ($ids as $id) if (!is_int($id) || $id<=0) return self::failure('客户编号无效');
        if ($gradeId>0) {
            if (self::competingProvider()!=='' || !Db::name('addon_six_customer_grade')->where('id',$gradeId)->where('status',1)->find())
                return self::failure('请选择当前可用的等级');
        }
        return Db::transaction(static function () use ($ids,$gradeId) {
            if (Db::name('client')->whereIn('id',$ids)->count()!==count($ids)) return self::failure('所选客户有不存在的记录');
            $days=AutoGrade::policy()['valid_days'];
            foreach ($ids as $id) {
                if ($gradeId>0) {
                    Db::execute('INSERT INTO '.Schema::table('addon_six_customer_grade_client').' (`client_id`,`grade_id`,`update_time`,`source`,`expires_at`) VALUES (?,?,?,\'manual\',?) ON DUPLICATE KEY UPDATE `grade_id`=VALUES(`grade_id`),`update_time`=VALUES(`update_time`),`source`=\'manual\',`expires_at`=VALUES(`expires_at`)',[$id,$gradeId,time(),$days>0?time()+$days*86400:0]);
                    Db::name('addon_six_customer_grade_auto_block')->where('client_id',$id)->delete();
                } else {
                    Db::name('addon_six_customer_grade_client')->where('client_id',$id)->delete();
                    Db::execute('INSERT IGNORE INTO '.Schema::table('addon_six_customer_grade_auto_block').' (client_id) VALUES (?)',[$id]);
                }
                if (AutoGrade::policy()['renew_enabled']) AutoGrade::syncClientRenew($id);
            }
            return ['status'=>200,'msg'=>'success','data'=>['count'=>count($ids),'grade_id'=>$gradeId]];
        });
    }

    private static function eligible(int $clientId, int $productId): ?array
    {
        if ($clientId <= 0 || $productId <= 0) return null;
        $specific=Db::name('addon_six_customer_grade_client')->alias('a')
            ->join('addon_six_customer_grade g','g.id=a.grade_id')
            ->join('addon_six_customer_grade_product p','p.grade_id=g.id')
            ->field('g.id grade_id,g.name,p.discount_percent,p.discount_type,p.fixed_discount')
            ->where('a.client_id',$clientId)->where('p.product_id',$productId)
            ->where('g.status',1)->whereRaw('(a.expires_at=0 OR a.expires_at>?)',[time()])->find();
        if($specific)return $specific;
        $product=Db::name('product')->where('id',$productId)->where('hidden',0)->find();
        if(!$product||!empty($product['product_id'])||(int)($product['product_group_id']??0)<=0)return null;
        $group=Db::name('product_group')->where('id',(int)$product['product_group_id'])->where('hidden',0)->find();
        if(!$group||(int)($group['parent_id']??0)<=0)return null;
        return Db::name('addon_six_customer_grade_client')->alias('a')
            ->join('addon_six_customer_grade g','g.id=a.grade_id')
            ->join('addon_six_customer_grade_group p','p.grade_id=g.id')
            ->field('g.id grade_id,g.name,p.discount_percent,p.discount_type,p.fixed_discount')
            ->where('a.client_id',$clientId)->where('p.group_id',(int)$product['product_group_id'])
            ->where('g.status',1)->whereRaw('(a.expires_at=0 OR a.expires_at>?)',[time()])->find();
    }

    private static function quoteOptions(array $entry): ?array
    {
        $options = $entry['config_options'] ?? [];
        if (!is_array($options)) return null;
        $fields = $entry['customfield'] ?? [];
        $moduleFields = $options['customfield'] ?? [];
        if (!is_array($fields) || !is_array($moduleFields)) return null;

        // Product settle forwards the entry fields to after_order_create.
        // Cart settle associates the same stored fields with each host.
        // A code present only in quote options would never reach that hook.
        $coupon = $fields['promo_code'] ?? '';
        if (!is_string($coupon)) return null;
        foreach ([$options, $moduleFields] as $mirror) {
            $code = $mirror['promo_code'] ?? '';
            if (!is_string($code) || ($code !== '' && $code !== $coupon)) return null;
        }
        foreach ([$fields, $moduleFields] as $details) {
            $promotion = $details['event_promotion'] ?? '';
            if ($promotion !== '' && (!is_scalar($promotion) || !isset($options['event_promotion'])
                || (string)$promotion !== (string)$options['event_promotion'])) return null;
        }
        if ($coupon !== '') $options['promo_code'] = $coupon;
        return $options;
    }

    public static function quote(array $event): array
    {
        $clientId = (int)($event['client_id'] ?? 0);
        $productId = (int)($event['product_id'] ?? 0);
        // Only new hosts and explicitly enabled ordinary renewals qualify.
        // V10 supplies the beneficiary in the pricing event. Checkout ownership
        // is enforced separately in before() and after().
        $scene=$event['scene']??'';
        if ($scene!=='host' && !($scene==='renew' && AutoGrade::policy()['renew_enabled']))
            return self::failure('not applicable');
        if (
            !isset($event['amount']) || !is_numeric($event['amount'])
            || (float)$event['amount'] <= 0) return self::failure('not applicable');
        $grade = self::eligible($clientId,$productId);
        if (!$grade) return self::failure('not applicable');
        if (self::competingProvider() !== '') return self::failure('not applicable');
        $amount = bcadd((string)$event['amount'], '0', 2);
        $discount = ($grade['discount_type']??'percent')==='fixed'
            ? (bccomp((string)$grade['fixed_discount'],$amount,2)>0?$amount:(string)$grade['fixed_discount'])
            : bcdiv(bcmul($amount, (string)$grade['discount_percent'], 4), '100', 2);
        if (bccomp($discount,'0',2) <= 0) return self::failure('not applicable');
        // V10 also asks for the next renewal during the same calculation.
        // Only the initial term belongs to this order's discount reconciliation.
        if (self::$capturing && $scene === 'host') self::$capturedQuotes[] = [
            'client_id'=>$clientId,'product_id'=>$productId,'discount'=>$discount,
        ];
        return ['status'=>200,'msg'=>'success','data'=>['discount'=>$discount]];
    }

    /** Capture this provider's normal native quote without creating a second pricing rule. */
    public static function captureNativeQuote(array $param): array
    {
        $previousCapturing = self::$capturing;
        $previousQuotes = self::$capturedQuotes;
        self::$capturing = true;
        self::$capturedQuotes = [];
        try {
            $quote = (new ProductModel())->productCalculatePrice($param);
            $ownQuotes = self::$capturedQuotes;
        } finally {
            self::$capturing = $previousCapturing;
            self::$capturedQuotes = $previousQuotes;
        }
        return ['quote'=>$quote, 'own_quotes'=>$ownQuotes];
    }

    /** Keep only the native quote that the adapter actually adopted. */
    public static function adoptNativeQuote(array $quote): void
    {
        if (!self::$capturing) return;
        self::$capturedQuotes = array_values(array_filter(self::$capturedQuotes,
            function ($previous) use ($quote) {
                return $previous['client_id'] !== $quote['client_id']
                    || $previous['product_id'] !== $quote['product_id'];
            }));
        self::$capturedQuotes[] = $quote;
    }

    public static function before(array $event): array
    {
        self::$pending = null;
        // V10 can re-enable an installed addon without invoking install().
        // Let the existing grade provider own the bill; never veto checkout.
        if (self::competingProvider() !== '') return ['status'=>200];
        $clientId = (int)($event['client_id'] ?? 0);
        if ($clientId <= 0 || (int)get_client_id() !== $clientId
            || app('http')->getName() !== 'home'
            || (int)(request()->param('is_downstream') ?? 0) === 1) {
            return ['status'=>200];
        }
        $entries = isset($event['cart']) && is_array($event['cart']) ? $event['cart']
            : (isset($event['param']) && is_array($event['param']) ? [$event['param']] : []);
        $planned = [];
        $hasDiscount = false;
        foreach ($entries as $entry) {
            if (!is_array($entry) || !empty($entry['config_options']['host_id'])) continue;
            $pid = (int)($entry['product_id'] ?? 0);
            $qty = (int)($entry['qty'] ?? 1);
            if ($pid <= 0 || $qty < 1) continue;
            $grade = self::eligible($clientId,$pid);
            if ($qty > 1000) {
                if ($grade) return self::failure('等级优惠单次最多支持1000件，请减少数量后重试');
                continue;
            }
            $cents = 0;
            if ($grade) {
                $quoteOptions = self::quoteOptions($entry);
                if ($quoteOptions === null) return self::failure('等级订单的优惠码或活动组合无法核对');
                self::$capturedQuotes = [];
                self::$capturing = true;
                try {
                    $quote = Quote::calculate([
                        'product_id'=>$pid, 'qty'=>$qty,
                        'config_options'=>$quoteOptions,
                    ]);
                } finally {
                    self::$capturing = false;
                }
                if (($quote['status'] ?? 400) !== 200) return self::failure('等级商品报价失败');
                if (isset($entry['discount']) && is_numeric($entry['discount'])
                    && (float)$entry['discount'] > 0) return self::failure('商品结算已含其他等级折扣');
                $own = array_values(array_filter(self::$capturedQuotes, function($row) use ($clientId,$pid) {
                    return $row['client_id'] === $clientId && $row['product_id'] === $pid;
                }));
                $ownDiscount = count($own) === 1 ? $own[0]['discount'] : '0';
                $quotedDiscount = (string)($quote['data']['discount'] ?? '0');
                if (!is_numeric($quotedDiscount)
                    || (bccomp($quotedDiscount,'0',2) > 0
                        && (count($own) !== 1 || bccomp($quotedDiscount,$ownDiscount,2) !== 0))) {
                    return self::failure('商品原生报价包含其他等级折扣');
                }
                if (isset($entry['price'])) {
                    if (!is_numeric($entry['price'])
                        || !isset($quote['data']['price']) || !is_numeric($quote['data']['price'])
                        || (empty($entry['sub_host']) && bccomp(bcmul((string)$entry['price'],(string)$qty,2),
                            (string)$quote['data']['price'],2) !== 0)) {
                        return self::failure('商品结算基数与原生报价不一致');
                    }
                }
                $total = (string)($quote['data']['price_client_level_discount'] ?? '0');
                if (!is_numeric($total) || bccomp($total,'0',2) < 0) return self::failure('等级商品折扣报价无效');
                $fullGradeTotal = bcmul($ownDiscount,(string)$qty,2);
                $partialGradeTotal = bcmul($ownDiscount,(string)max(0,$qty-1),2);
                // Core assigns the once-only coupon/event to the first host;
                // grade applies to the remaining hosts in native creation order.
                $partial = $qty > 1 && bccomp($total,'0',2) > 0
                    && bccomp($total,$partialGradeTotal,2) === 0
                    && bccomp($total,$fullGradeTotal,2) !== 0;
                if (bccomp($total,'0',2) > 0
                    && (count($own) !== 1
                        || (!$partial && bccomp($total,$fullGradeTotal,2) !== 0))) {
                    return self::failure('等级折扣并非当前插件的原生报价');
                }
                $remaining = (string)($quote['data']['price_total'] ?? '0');
                if (!is_numeric($remaining) || bccomp($remaining,'0',2) < 0) return self::failure('等级商品应付报价无效');
                // A zero quote can include an earned grade discount. Keep
                // the quoted grade amount for the native order adjustment.
                $cents = (int)round((float)$total * 100);
                if ($cents > 0) $hasDiscount = true;
            }
            $per = $grade && !empty($partial) ? (int)round((float)$ownDiscount*100) : intdiv($cents,$qty);
            $remainder = $cents % $qty;
            for ($i=0; $i<$qty; $i++) {
                $planned[] = ['product_id'=>$pid,
                    'cents'=>$grade && !empty($partial) ? ($i===0 ? 0 : $per) : $per + ($i<$remainder ? 1 : 0),
                    'grade_id'=>$grade ? (int)$grade['grade_id'] : 0];
            }
        }
        if ($hasDiscount) self::$pending = ['client_id'=>$clientId,'items'=>$planned];
        return ['status'=>200];
    }

    public static function after(array $event): bool
    {
        $plan = self::$pending;
        self::$pending = null;
        if (!$plan) return true;
        $orderId = (int)($event['id'] ?? 0);
        $order = $orderId ? Db::name('order')->where('id',$orderId)->find() : null;
        if (!$order || (int)$order['client_id'] !== $plan['client_id']
            || $order['type'] !== 'new' || $order['status'] !== 'Unpaid') {
            throw new \RuntimeException('Customer grade order context mismatch');
        }
        $items = Db::name('order_item')->alias('oi')->join('host h','h.id=oi.host_id')
            ->where('oi.order_id',$orderId)->where('oi.type','host')->where('h.is_sub',0)
            ->field('oi.*')->order('oi.id','asc')->select()->toArray();
        $queue = $plan['items'];
        foreach ($items as $item) {
            if (!$queue || (int)$queue[0]['product_id'] !== (int)$item['product_id']) continue;
            $expected = array_shift($queue);
            if ($expected['cents'] <= 0) continue;
            if ((int)$item['client_id'] !== $plan['client_id'] || (int)$item['host_id'] <= 0) {
                throw new \RuntimeException('Customer grade item owner mismatch');
            }
            $already = Db::name('addon_six_customer_grade_application')
                ->where('order_item_id',$item['id'])->find();
            if ($already) continue;
            $amount = number_format($expected['cents']/100,2,'.','');
            Db::name('addon_six_customer_grade_application')->insert([
                'order_item_id'=>$item['id'],'order_id'=>$orderId,
                'client_id'=>$plan['client_id'],'grade_id'=>$expected['grade_id'],
                'discount_amount'=>$amount,'create_time'=>time()]);
            $result = (new OrderModel())->updateAmount([
                'id'=>$orderId,'order_item_id'=>$item['id'],
                'amount'=>'-'.$amount,'description'=>'客户等级新购减免',
            ]);
            if (($result['status'] ?? 400) !== 200) {
                throw new \RuntimeException('Customer grade native amount adjustment failed');
            }
        }
        if ($queue) throw new \RuntimeException('Customer grade host count mismatch');
        return true;
    }
}
