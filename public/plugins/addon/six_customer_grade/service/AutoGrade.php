<?php
namespace addon\six_customer_grade\service;

use think\facade\Db;

final class AutoGrade
{
    public static function policy(): array
    {
        $row=Db::name('addon_six_customer_grade_policy')->where('id',1)->find() ?: [];
        return ['auto_enabled'=>(int)($row['auto_enabled']??0), 'renew_enabled'=>(int)($row['renew_enabled']??0),
            'valid_days'=>(int)($row['valid_days']??0),
            'tiers'=>Db::name('addon_six_customer_grade_tier')->order('threshold','asc')->select()->toArray()];
    }

    public static function save(array $input): array
    {
        foreach (['auto_enabled','renew_enabled'] as $flag) {
            if (!in_array($input[$flag]??null,[0,1,'0','1'],true)) return ['status'=>400,'msg'=>'开关值无效'];
        }
        $days=$input['valid_days']??null;
        if (!ctype_digit((string)$days) || (int)$days>3650) return ['status'=>400,'msg'=>'有效期须为 0 至 3650 天'];
        $tiers=$input['tiers']??null;
        if (!is_array($tiers) || count($tiers)>100) return ['status'=>400,'msg'=>'门槛格式无效'];
        $clean=[];
        $thresholds=[];
        foreach ($tiers as $tier) {
            $id=$tier['grade_id']??null;$amount=$tier['threshold']??null;
            if (!ctype_digit((string)$id) || (int)$id<1 || isset($clean[$id]) ||
                !is_string($amount) || !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',$amount) ||
                bccomp($amount,'0',2)<=0 || isset($thresholds[bcadd($amount,'0',2)]) ||
                !Db::name('addon_six_customer_grade')->where('id',$id)->find()) return ['status'=>400,'msg'=>'等级门槛无效或重复'];
            $clean[(int)$id]=$amount;
            $thresholds[bcadd($amount,'0',2)]=true;
        }
        if ((int)$input['auto_enabled'] && !$clean) return ['status'=>400,'msg'=>'请先配置至少一个消费门槛'];
        if (!(int)$input['renew_enabled'] && !self::restoreAll())
            return ['status'=>400,'msg'=>'有实例续费金额已被外部修改，请先核对，不能关闭续费折扣'];
        Db::transaction(static function () use ($input,$days,$clean) {
            Db::execute('INSERT INTO '.Schema::table('addon_six_customer_grade_policy').
                ' (id,auto_enabled,renew_enabled,valid_days,updated_at,auto_cursor) VALUES (1,?,?,?,?,0) ON DUPLICATE KEY UPDATE auto_enabled=VALUES(auto_enabled),renew_enabled=VALUES(renew_enabled),valid_days=VALUES(valid_days),updated_at=VALUES(updated_at),auto_cursor=0',
                [(int)$input['auto_enabled'],(int)$input['renew_enabled'],(int)$days,time()]);
            Db::name('addon_six_customer_grade_tier')->where('grade_id','>',0)->delete();
            foreach ($clean as $id=>$amount) Db::name('addon_six_customer_grade_tier')->insert(['grade_id'=>$id,'threshold'=>$amount]);
        });
        if ((int)$input['renew_enabled']) {
            foreach (Db::name('addon_six_customer_grade_renew_host')->alias('rh')
                ->join('host h','h.id=rh.host_id')->distinct(true)->column('h.client_id') as $clientId)
                self::syncClientRenew((int)$clientId);
        }
        return ['status'=>200,'msg'=>'success','data'=>self::policy()];
    }

    public static function netSpend(int $clientId): string
    {
        if ($clientId<1) return '0.00';
        $orders=Schema::table('order');
        $items=Schema::table('order_item');
        $records=Schema::table('refund_record');
        $eligible="o.client_id=? AND o.status IN ('Paid','Refunded') AND o.pay_time>0 AND o.type IN ('new','renew','upgrade')";
        // One balance per eligible order. Older order refunds may have no channel split.
        $rows=Db::query("SELECT o.id,o.amount,COALESCE(SUM(CASE WHEN r.refund_credit+r.refund_gateway>0
                THEN r.refund_credit+r.refund_gateway ELSE GREATEST(r.amount,0) END),0) AS returned
            FROM $orders o LEFT JOIN $records r ON r.order_id=o.id AND r.refund_type='order'
                AND r.status='Refunded' AND r.client_id IN (0,o.client_id)
            WHERE $eligible GROUP BY o.id,o.amount",[$clientId]);
        $balance=[];
        foreach ($rows as $row) {
            $net=bcsub((string)$row['amount'],(string)$row['returned'],2);
            if (bccomp($net,'0',2)>0) $balance[$row['id']]=$net;
        }
        if (!$balance) return '0.00';

        // V10 records instance refunds against the host, possibly with order_id=0.
        // Spend each completed channel split once across the host's original and renewal bills.
        $remaining=Db::query("SELECT host_id,SUM(refund_credit+refund_gateway) AS returned FROM $records
            WHERE client_id=? AND host_id>0 AND status='Refunded' AND refund_type='addon'
            AND refund_credit>=0 AND refund_gateway>=0 GROUP BY host_id HAVING returned>0",[$clientId]);
        if ($remaining) {
            $refunds=array_column($remaining,'returned','host_id');
            $lines=Db::query("SELECT i.host_id,i.order_id,SUM(i.amount) AS subtotal FROM $items i
                JOIN $orders o ON o.id=i.order_id WHERE $eligible AND i.host_id>0
                GROUP BY i.host_id,i.order_id HAVING subtotal>0 ORDER BY i.host_id,i.order_id",[$clientId]);
            foreach ($lines as $line) {
                $host=$line['host_id'];
                $id=$line['order_id'];
                if (!isset($refunds[$host],$balance[$id])) continue;
                $amount=(string)$refunds[$host];
                foreach ([$line['subtotal'],$balance[$id]] as $limit) {
                    if (bccomp($amount,(string)$limit,2)>0) $amount=(string)$limit;
                }
                $balance[$id]=bcsub($balance[$id],$amount,2);
                $refunds[$host]=bcsub($refunds[$host],$amount,2);
            }
        }
        $total='0.00';
        foreach ($balance as $net) $total=bcadd($total,$net,2);
        return $total;
    }

    public static function onHostRefund(array $event): void
    {
        $hostId=(int)($event['host_id']??0);
        if ($hostId<1 || !self::policy()['auto_enabled']) return;
        $clients=Db::name('refund_record')->where('host_id',$hostId)->where('refund_type','addon')
            ->where('status','Refunded')->where('client_id','>',0)->distinct(true)->column('client_id');
        foreach ($clients as $clientId) self::refresh((int)$clientId,false);
    }

    public static function discountAtPayment(array $event): bool
    {
        $orderId=(int)($event['order_id']??0);
        if ($orderId<1) return false;
        $order=Db::name('order')->where('id',$orderId)->whereIn('status',['Paid','Refunded'])
            ->where('pay_time','>',0)->field('id,client_id,type,pay_time')->find();
        if (!$order || $order['type']!=='renew') return false;
        try {
            if (Db::name('addon_six_customer_grade_discount_order')->where('order_id',$orderId)->find()) return true;
        } catch (\Throwable $error) {
            if (strpos($error->getMessage(),'42S02')===false || strpos($error->getMessage(),'discount_order')===false) throw $error;
            // Before migration use only the verified live renewal price below.
        }
        $items=Db::name('order_item')->where('order_id',$orderId)->where('type','renew')
            ->field('client_id,host_id,amount')->select()->toArray();
        foreach ($items as $item) {
            $hostId=(int)$item['host_id'];
            if ($hostId<1 || (int)$item['client_id']!==(int)$order['client_id']) continue;
            $host=Db::name('host')->where('id',$hostId)->field('client_id,renew_amount')->find();
            $tracked=Db::name('addon_six_customer_grade_renew_host')->where('host_id',$hostId)
                ->field('enabled_at,original_amount,applied_amount')->find();
            if (!$host || !$tracked || (int)$host['client_id']!==(int)$order['client_id']
                || (int)$tracked['enabled_at']>(int)$order['pay_time']
                || bccomp((string)$host['renew_amount'],(string)$tracked['applied_amount'],2)!==0
                || bccomp((string)$tracked['original_amount'],(string)$tracked['applied_amount'],2)<=0
                || bccomp((string)$item['amount'],(string)$tracked['applied_amount'],2)!==0) continue;
            return true;
        }
        return false;
    }

    public static function captureDiscountAtPayment(array $event): void
    {
        $id=(int)($event['id']??0);
        if ($id<1 || !self::discountAtPayment(['order_id'=>$id])) return;
        Db::execute('INSERT IGNORE INTO '.Schema::table('addon_six_customer_grade_discount_order').
            ' (order_id,recorded_at) VALUES (?,?)',[$id,time()]);
    }

    public static function refresh(int $clientId, bool $paymentEvent=false): void
    {
        if ($clientId<1) return;
        $policy=self::policy();
        if (!$policy['auto_enabled']) return;
        Db::transaction(static function () use ($clientId,$policy,$paymentEvent) {
            if (!Db::name('client')->where('id',$clientId)->lock(true)->find()) return;
            if (!$paymentEvent && Db::name('addon_six_customer_grade_auto_block')->where('client_id',$clientId)->find()) return;
            if ($paymentEvent) Db::name('addon_six_customer_grade_auto_block')->where('client_id',$clientId)->delete();
            $grant=Db::name('addon_six_customer_grade_client')->where('client_id',$clientId)->lock(true)->find();
            // The scheduled scan may backfill a new policy, but cannot silently renew an expired grant.
            if ($grant && (int)$grant['expires_at']>0 && (int)$grant['expires_at']<=time() && !$paymentEvent) return;
            if ($grant && $grant['source']!=='auto' && ((int)$grant['expires_at']===0 || (int)$grant['expires_at']>time())) return;
            $net=self::netSpend($clientId);
            $best=0;$highest='0.00';
            foreach ($policy['tiers'] as $tier) {
                if (bccomp($net,(string)$tier['threshold'],2)>=0 &&
                    bccomp((string)$tier['threshold'],$highest,2)>=0 &&
                    Db::name('addon_six_customer_grade')->where('id',$tier['grade_id'])->where('status',1)->find()) {
                    $best=(int)$tier['grade_id'];$highest=(string)$tier['threshold'];
                }
            }
            if (!$best) {
                if ($grant) Db::name('addon_six_customer_grade_client')->where('client_id',$clientId)->where('source','auto')->delete();
                return;
            }
            $expires=$policy['valid_days']>0?time()+$policy['valid_days']*86400:0;
            if ($grant && !$paymentEvent) $expires=(int)$grant['expires_at'];
            if ($grant && (int)$grant['grade_id']===$best && ((int)$grant['expires_at']===0 || (int)$grant['expires_at']>time()) && !$paymentEvent) return;
            Db::execute('INSERT INTO '.Schema::table('addon_six_customer_grade_client').
                ' (client_id,grade_id,update_time,source,expires_at) VALUES (?,?,?,\'auto\',?) ON DUPLICATE KEY UPDATE grade_id=VALUES(grade_id),update_time=VALUES(update_time),source=VALUES(source),expires_at=VALUES(expires_at)',
                [$clientId,$best,time(),$expires]);
        });
        if ($policy['renew_enabled']) self::syncClientRenew($clientId);
    }

    public static function onOrder(array $event, bool $payment=true): void
    {
        $id=(int)($event['id']??0);
        $clientId=$id>0?(int)Db::name('order')->where('id',$id)->value('client_id'):0;
        if ($clientId && $payment) {
            Db::transaction(static function () use ($id,$clientId) {
                $new=Db::execute('INSERT IGNORE INTO '.Schema::table('addon_six_customer_grade_auto_event').
                    ' (order_id,handled_at) VALUES (?,?)',[$id,time()]);
                if ($new) self::refresh($clientId,true);
            });
        } elseif ($clientId) self::refresh($clientId,false);
        if ($clientId && self::policy()['renew_enabled']) {
            $hosts=Db::name('order_item')->where('order_id',$id)->where('type','host')->column('host_id');
            foreach ($hosts as $hostId) {
                try { self::enableRenewHosts([(int)$hostId],$clientId); }
                catch (\InvalidArgumentException $ignored) { /* Other host types have no renewal price. */ }
            }
        }
    }

    public static function hosts(int $clientId=0,int $productId=0,int $page=1): array
    {
        $query=Db::name('host')->alias('h')->join('client c','c.id=h.client_id')
            ->join('product p','p.id=h.product_id')
            ->whereIn('h.billing_cycle',['recurring_prepayment','recurring_postpaid']);
        if ($clientId>0) $query->where('h.client_id',$clientId);
        if ($productId>0) $query->where('h.product_id',$productId);
        $count=(clone $query)->count();
        return ['list'=>$query->leftJoin('addon_six_customer_grade_renew_host rh','rh.host_id=h.id')
            ->field('h.id,h.client_id,c.username,h.product_id,p.name AS product_name,h.billing_cycle,h.renew_amount,h.discount_renew_price,h.renew_use_current_client_level,rh.original_amount,rh.applied_amount')
            ->order('h.id','desc')->page(max(1,min($page,10000)),20)->select()->toArray(),'count'=>$count];
    }

    public static function enableRenewHosts(array $ids,int $clientId=0,bool $enable=true): array
    {
        if ($enable && !self::policy()['renew_enabled']) return ['status'=>400,'msg'=>'请先启用续费折扣'];
        if (!$ids || count($ids)>100 || count($ids)!==count(array_unique($ids))) return ['status'=>400,'msg'=>'选择 1 至 100 个不同实例'];
        $changed=0;
        Db::transaction(static function () use ($ids,$clientId,$enable,&$changed) {
            foreach ($ids as $id) {
                if (!is_int($id) || $id<1) throw new \InvalidArgumentException('实例编号无效');
                $host=Db::name('host')->where('id',$id)->lock(true)->find();
                if (!$host || ($clientId>0 && (int)$host['client_id']!==$clientId)
                    || !in_array($host['billing_cycle'],['recurring_prepayment','recurring_postpaid'],true)) {
                    throw new \InvalidArgumentException('实例不存在、客户不符或不支持普通续费');
                }
                $tracked=Db::name('addon_six_customer_grade_renew_host')->where('host_id',$id)->find();
                if ($enable) {
                    if (!$tracked && (bccomp((string)$host['renew_amount'],(string)$host['base_renew_amount'],2)!==0
                        || bccomp((string)$host['discount_renew_price'],'0',2)>0))
                        throw new \InvalidArgumentException('实例续费金额已被人工或其他优惠调整，不能自动叠加');
                    if ($tracked && bccomp((string)$host['renew_amount'],(string)$tracked['applied_amount'],2)!==0)
                        throw new \InvalidArgumentException('实例续费金额已被外部调整，请先核对后再处理');
                    $quote=Grades::quote(['client_id'=>(int)$host['client_id'],'product_id'=>(int)$host['product_id'],
                        'scene'=>'renew','amount'=>(string)$host['renew_amount']]);
                    if (($quote['status']??0)!==200) throw new \InvalidArgumentException('该实例当前没有可用等级续费规则');
                }
                if (!$enable && !$tracked) throw new \InvalidArgumentException('实例并非由本插件开启，不能还原');
                if (!$enable && bccomp((string)$host['renew_amount'],(string)$tracked['applied_amount'],2)!==0)
                    throw new \InvalidArgumentException('实例续费金额已被外部调整，不能自动还原');
                if ($enable && !$tracked) {
                    Db::name('addon_six_customer_grade_renew_host')->insert([
                        'host_id'=>$id,'previous_flag'=>(int)$host['renew_use_current_client_level'],'enabled_at'=>time(),
                        'original_amount'=>$host['renew_amount'],'applied_amount'=>$host['renew_amount'],
                        'previous_applied_amount'=>$host['renew_amount']]);
                    $changed++;
                }
                if ($enable) {
                    // V10's renewal model only recognises its proprietary grade addon. It
                    // reads host.renew_amount for the active cycle, so calculate once from
                    // the saved original amount and keep that amount for exact reversal.
                    $base=$tracked ? (string)$tracked['original_amount'] : (string)$host['renew_amount'];
                    $actual=Grades::quote(['client_id'=>(int)$host['client_id'],'product_id'=>(int)$host['product_id'],
                        'scene'=>'renew','amount'=>$base]);
                    $discount=(string)($actual['data']['discount']??'0.00');
                    $price=bcsub($base,$discount,2);
                    Db::name('host')->where('id',$id)->update(['renew_amount'=>$price]);
                    Db::name('addon_six_customer_grade_renew_host')->where('host_id',$id)->update([
                        'previous_applied_amount'=>$host['renew_amount'],'applied_amount'=>$price]);
                } elseif (!$enable) {
                    Db::name('host')->where('id',$id)->update(['renew_amount'=>$tracked['original_amount'],
                        'renew_use_current_client_level'=>$tracked['previous_flag']]);
                    Db::name('addon_six_customer_grade_renew_host')->where('host_id',$id)->delete();
                    $changed++;
                }
            }
        });
        return ['status'=>200,'msg'=>'success','data'=>['checked'=>count($ids),'changed'=>$changed]];
    }

    public static function syncClientRenew(int $clientId): void
    {
        $ids=Db::name('addon_six_customer_grade_renew_host')->alias('rh')
            ->join('host h','h.id=rh.host_id')->where('h.client_id',$clientId)->column('rh.host_id');
        foreach ($ids as $id) {
            $tracked=Db::name('addon_six_customer_grade_renew_host')->where('host_id',$id)->find();
            $host=Db::name('host')->where('id',$id)->find();
            if (!$tracked || !$host) continue;
            if (bccomp((string)$host['renew_amount'],(string)$tracked['applied_amount'],2)!==0) continue;
            $base=(string)$tracked['original_amount'];
            $quote=Grades::quote(['client_id'=>$clientId,'product_id'=>(int)$host['product_id'],
                'scene'=>'renew','amount'=>$base]);
            $discount=(string)($quote['data']['discount']??'0.00');
            $price=bcsub($base,$discount,2);
            if (bccomp($price,(string)$tracked['applied_amount'],2)===0) continue;
            Db::name('host')->where('id',$id)->update(['renew_amount'=>$price]);
            Db::name('addon_six_customer_grade_renew_host')->where('host_id',$id)->update([
                'previous_applied_amount'=>$tracked['applied_amount'],'applied_amount'=>$price]);
        }
    }

    public static function syncNativeRenewalRead($host): void
    {
        static $busy=false;
        if ($busy) return;
        $data=$host->getData();
        $hostId=(int)($data['id']??0);
        $clientId=(int)($data['client_id']??0);
        if ($hostId<1 || $clientId<1) return;
        $request=request();
        if (!in_array($request->method(),['GET','POST'],true)
            || !preg_match('~(?:^|/)host/(\d+)/renew$~D',$request->pathinfo(),$match)
            || (int)$match[1]!==$hostId) return;
        $appName=app('http')->getName();
        if (!(($appName==='home' && (int)($request->client_id??0)===$clientId)
            || ($appName==='admin' && (int)($request->admin_id??0)>0))) return;
        if (!Db::name('addon_six_customer_grade_renew_host')->where('host_id',$hostId)->find()
            || !self::policy()['renew_enabled']) return;
        $busy=true;
        try {
            self::syncClientRenew($clientId);
            $fresh=Db::name('host')->where('id',$hostId)->value('renew_amount');
            if ($fresh!==null) $host->renew_amount=$fresh;
        } finally { $busy=false; }
    }

    public static function preserveNativeRenewal($host): void
    {
        $data=$host->getData();
        $id=(int)($data['id']??0);
        if ($id<1) return;
        $tracked=Db::name('addon_six_customer_grade_renew_host')->where('host_id',$id)->find();
        if (!$tracked) return;
        $changed=$host->getChangedData();
        $origin=$host->getOrigin();
        if (!array_key_exists('renew_amount',$changed) || !array_key_exists('due_time',$changed)) return;
        if (!isset($origin['due_time'],$origin['renew_amount'],$origin['billing_cycle_name'],$data['billing_cycle_name'])) return;
        if ((int)$changed['due_time'] <= (int)$origin['due_time']) return;
        if ((string)$data['billing_cycle_name'] !== (string)$origin['billing_cycle_name']) {
            // Native renewal selected a different cycle. Its new amount is a
            // separate price, so the saved old-cycle base must never restore it.
            Db::name('addon_six_customer_grade_renew_host')->where('host_id',$id)->delete();
            return;
        }
        if (bccomp((string)$origin['renew_amount'],(string)$tracked['applied_amount'],2)!==0
            || bccomp((string)$changed['renew_amount'],(string)$tracked['previous_applied_amount'],2)!==0) return;
        $host->renew_amount=$tracked['applied_amount'];
    }

    public static function restoreAll(): bool
    {
        $ids=Db::name('addon_six_customer_grade_renew_host')->column('host_id');
        foreach ($ids as $id) {
            $tracked=Db::name('addon_six_customer_grade_renew_host')->where('host_id',$id)->find();
            $host=Db::name('host')->where('id',$id)->find();
            if ($host && $tracked && bccomp((string)$host['renew_amount'],(string)$tracked['applied_amount'],2)!==0)
                return false;
        }
        foreach ($ids as $id) self::enableRenewHosts([(int)$id],0,false);
        return true;
    }

    public static function expire(): void
    {
        if (!self::policy()['auto_enabled']) return;
        $cursor=(int)Db::name('addon_six_customer_grade_policy')->where('id',1)->value('auto_cursor');
        $clients=Db::name('client')->where('id','>',$cursor)->order('id','asc')->limit(100)->column('id');
        foreach ($clients as $id) self::refresh((int)$id);
        Db::name('addon_six_customer_grade_policy')->where('id',1)
            ->update(['auto_cursor'=>$clients ? (int)end($clients) : 0]);
    }
}

