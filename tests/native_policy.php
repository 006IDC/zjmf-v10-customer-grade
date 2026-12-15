<?php
declare(strict_types=1);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
use think\facade\Db;
use addon\six_customer_grade\service\{AutoGrade,Grades,Schema};
if (PHP_SAPI!=='cli' || count($argv)!==4
    || !preg_match('/^grade_test_tri_[a-z0-9]+$/D',$argv[3])) exit(2);
$official=realpath($argv[1]);$socket=realpath($argv[2]);$database=$argv[3];
if (!$official || !is_file($official.'/vendor/autoload.php') || !$socket
    || filetype($socket)!=='socket' || strpos($socket,'/private/tmp/')!==0) exit(2);
define('APP_DEBUG',false);define('DATABASE_HOSTNAME','localhost');define('DATABASE_NAME',$database);
define('DATABASE_USERNAME','root');define('DATABASE_PASSWORD','');define('DATABASE_PORT','3306');
define('DATABASE_CHARSET','utf8mb4');define('DIR_ADMIN','admin');define('AUTHCODE','synthetic-grade-test');
define('IS_ZKEYS',false);define('IDCSMART_ROOT',$official.'/');define('WEB_ROOT',$official.'/public/');
define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
ini_set('pdo_mysql.default_socket',$socket);
$loader=require $official.'/vendor/autoload.php';
$loader->setPsr4('addon\\six_customer_grade\\',dirname(__DIR__).'/public/plugins/addon/six_customer_grade/');
require_once dirname(__DIR__).'/public/plugins/addon/six_customer_grade/service/Schema.php';
require_once dirname(__DIR__).'/public/plugins/addon/six_customer_grade/service/Grades.php';
require_once dirname(__DIR__).'/public/plugins/addon/six_customer_grade/service/AutoGrade.php';
$app=new think\App($official);
$app->instance(\think\initializer\Error::class,new class extends \think\initializer\Error {
    public function init(think\App $app){parent::init($app);error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);}
});
$databaseConfig=require $official.'/config/database.php';
$databaseConfig['connections']['mysql']['socket']=$socket;
$app->config->set($databaseConfig,'database');
$app->initialize();
$db=$app->config->get('database');$db['connections']['mysql']['socket']=$socket;
$app->config->set($db,'database');
if (Db::query('SELECT DATABASE() AS db')[0]['db']!==$database) exit(3);
Schema::install();
Db::name('plugin')->where('name','IdcsmartClientLevel')->update(['status'=>0]);
Db::name('client')->insert(['id'=>8181,'username'=>'Synthetic Grade']);
$now=time();
Db::name('addon_six_customer_grade')->insertAll([
 ['id'=>8101,'name'=>'Bronze','status'=>1,'color'=>'#123456','remark'=>'','create_time'=>$now,'update_time'=>$now],
 ['id'=>8102,'name'=>'Silver','status'=>1,'color'=>'#123456','remark'=>'','create_time'=>$now,'update_time'=>$now]
]);
Db::name('addon_six_customer_grade_product')->insertAll([
 ['grade_id'=>8101,'product_id'=>4,'discount_percent'=>'5.00','discount_type'=>'percent','fixed_discount'=>0],
 ['grade_id'=>8102,'product_id'=>4,'discount_percent'=>'10.00','discount_type'=>'percent','fixed_discount'=>0]
]);
function check($condition,string $text): void { if(!$condition)throw new RuntimeException($text);echo "PASS $text\n"; }
$p=['auto_enabled'=>1,'renew_enabled'=>0,'valid_days'=>30,'tiers'=>[['grade_id'=>8101,'threshold'=>'100.00'],['grade_id'=>8102,'threshold'=>'200.00']]];
check(AutoGrade::save($p)['status']===200,'policy');
$q=['client_id'=>8181,'product_id'=>4,'amount'=>'100.00','scene'=>'host'];
check(Grades::quote($q)['status']!==200,'no tier before payment');
Db::name('order')->insert(['id'=>8181,'client_id'=>8181,'type'=>'new','status'=>'Paid','amount'=>'150.00','pay_time'=>$now]);
AutoGrade::onOrder(['id'=>8181]);
check(Grades::client(8181)['data']['grade_id']===8101,'first paid tier');
check(Grades::quote($q)['data']['discount']==='5.00','new purchase rate');
AutoGrade::onOrder(['id'=>8181]);
check(Db::name('addon_six_customer_grade_client')->where('client_id',8181)->count()===1,'paid hook idempotent');
Db::name('order')->insert(['id'=>8182,'client_id'=>8181,'type'=>'renew','status'=>'Paid','amount'=>'100.00','pay_time'=>$now+1]);
AutoGrade::onOrder(['id'=>8182]);
check(Grades::client(8181)['data']['grade_id']===8102,'paid upgrade');
check(Grades::quote(['scene'=>'renew']+$q)['status']!==200,'renew discount off by default');
$p['renew_enabled']=1;
check(AutoGrade::save($p)['status']===200 && Grades::quote(['scene'=>'renew']+$q)['data']['discount']==='10.00','native renew quote');
Db::name('refund_record')->insert(['id'=>8181,'order_id'=>8182,'client_id'=>8181,'status'=>'Pending','refund_type'=>'order','amount'=>'100.00','refund_credit'=>'100.00','refund_gateway'=>0]);
AutoGrade::onOrder(['id'=>8182],false);
check(Grades::client(8181)['data']['grade_id']===8102,'pending refund ignored');
Db::name('refund_record')->where('id',8181)->update(['status'=>'Refunded']);
Db::name('order')->where('id',8182)->update(['status'=>'Refunded']);
AutoGrade::onOrder(['id'=>8182],false);
check(Grades::client(8181)['data']['grade_id']===8101,'completed refund downgrades');
check(Grades::grant(8181,8102)['status']===200,'manual grant');
Db::name('refund_record')->where('id',8181)->update(['refund_credit'=>'150.00']);
AutoGrade::onOrder(['id'=>8182],false);
check(Grades::client(8181)['data']['grade_id']===8102 && Grades::client(8181)['data']['source']==='manual','manual grant protected');
Db::name('addon_six_customer_grade_client')->where('client_id',8181)->update(['expires_at'=>$now-1]);
check(Grades::quote($q)['status']!==200 && Grades::client(8181)['data']['grade_id']===0,'expired grant no quote');
AutoGrade::refresh(8181);
check(Grades::client(8181)['data']['grade_id']===0,'scheduled scan does not renew expired grant');
AutoGrade::onOrder(['id'=>8182],false);
check(Grades::client(8181)['data']['grade_id']===0,'refund does not reissue expired grant');
Db::name('order')->insert(['id'=>8183,'client_id'=>8181,'type'=>'new','status'=>'Paid','amount'=>'1.00','pay_time'=>$now+2]);
AutoGrade::onOrder(['id'=>8183]);
check(Grades::client(8181)['data']['grade_id']===8101 && Grades::client(8181)['data']['source']==='auto',
    'new payment or refund event re-evaluates expired grant');
Db::name('host')->insert(['id'=>8181,'client_id'=>8181,'product_id'=>4,'name'=>'Synthetic renewal host',
    'status'=>'Active','billing_cycle'=>'recurring_prepayment','billing_cycle_name'=>'monthly',
    'renew_amount'=>'156.00','base_renew_amount'=>'156.00','discount_renew_price'=>'0.00']);
check(AutoGrade::enableRenewHosts([8181],8181)['status']===200,'enable existing host renewal');
check(bccomp((string)Db::name('host')->where('id',8181)->value('renew_amount'),'148.20',2)===0,
    'native renewal amount discounted from original');
AutoGrade::enableRenewHosts([8181],8181);
check(bccomp((string)Db::name('host')->where('id',8181)->value('renew_amount'),'148.20',2)===0,
    'repeat enable never compounds discount');
Db::name('host')->where('id',8181)->update(['renew_amount'=>'150.00']);
$blocked=false;try {AutoGrade::enableRenewHosts([8181],8181,false);} catch(InvalidArgumentException $e) {$blocked=true;}
check($blocked,'external manual price protected');
Db::name('host')->where('id',8181)->update(['renew_amount'=>'148.20']);
check(AutoGrade::enableRenewHosts([8181],8181,false)['status']===200
    && bccomp((string)Db::name('host')->where('id',8181)->value('renew_amount'),'156.00',2)===0,
    'disable restores exact original renewal amount');
AutoGrade::enableRenewHosts([8181],8181);
Db::name('plugin')->insert(['name'=>'SixCustomerGrade','module'=>'addon','status'=>1]);
require dirname(__DIR__).'/public/plugins/addon/six_customer_grade/route.php';
Grades::grant(8181,8102);
AutoGrade::syncClientRenew(8181);
check(bccomp((string)Db::name('host')->where('id',8181)->value('renew_amount'),'140.40',2)===0,
    'tier change recalculates from original');
Db::name('order')->insert(['id'=>8250,'client_id'=>8181,'type'=>'renew','status'=>'Paid','amount'=>'140.40','pay_time'=>time()]);
Db::name('order_item')->insert(['order_id'=>8250,'client_id'=>8181,'type'=>'renew','host_id'=>8181,'amount'=>'140.40']);
check(AutoGrade::discountAtPayment(['order_id'=>8250]),'paid native renewal identifies actual grade discount');
$evidence=Schema::table('addon_six_customer_grade_discount_order');
Db::execute("RENAME TABLE $evidence TO grade_evidence_old");
try {
    check(AutoGrade::discountAtPayment(['order_id'=>8250]),'pre-upgrade renewal falls back to live discount');
} finally { Db::execute("RENAME TABLE grade_evidence_old TO $evidence"); }
AutoGrade::captureDiscountAtPayment(['id'=>8250]);
Db::name('host')->where('id',8181)->update(['renew_amount'=>'156.00']);
check(AutoGrade::discountAtPayment(['order_id'=>8250]),'discount evidence survives later host price change');
Db::name('host')->where('id',8181)->update(['renew_amount'=>'140.40']);
Db::name('order')->insert(['id'=>8251,'client_id'=>8181,'type'=>'renew','status'=>'Unpaid','amount'=>'140.40','pay_time'=>0]);
Db::name('order_item')->insert(['order_id'=>8251,'client_id'=>8181,'type'=>'renew','host_id'=>8181,'amount'=>'140.40']);
check(!AutoGrade::discountAtPayment(['order_id'=>8251]),'unpaid renewal has no discount evidence');
$nativeHost=\app\common\model\HostModel::where('id',8181)->find();
$nativeHost->save(['renew_amount'=>'148.20','due_time'=>$now+86400,'billing_cycle_name'=>'monthly']);
check(bccomp((string)Db::name('host')->where('id',8181)->value('renew_amount'),'140.40',2)===0,
    'native renewal writeback retains current tier price');
$plugin=\app\admin\model\PluginModel::where('name','SixCustomerGrade')->find();
$plugin->status=0;$plugin->save();
check(bccomp((string)Db::name('host')->where('id',8181)->value('renew_amount'),'156.00',2)===0
    && (int)AutoGrade::policy()['renew_enabled']===0,
    'native model disable restores renewal and closes policy');
$plugin->status=1;$plugin->save();
check(AutoGrade::save($p)['status']===200,'re-enable renewal policy');
AutoGrade::enableRenewHosts([8181],8181);
$nativeHost=\app\common\model\HostModel::where('id',8181)->find();
$nativeHost->save(['renew_amount'=>'468.00','due_time'=>$now+2*86400,'billing_cycle_name'=>'quarterly']);
check(Db::name('addon_six_customer_grade_renew_host')->where('host_id',8181)->count()===0
    && bccomp((string)Db::name('host')->where('id',8181)->value('renew_amount'),'468.00',2)===0
    && AutoGrade::restoreAll(), 'cycle change releases old price without overwrite');


// The core can refund an instance without attributing it to a single order.
Db::name('client')->insert(['id'=>8199,'username'=>'Synthetic instance refund']);
Db::name('order')->insert(['id'=>8199,'client_id'=>8199,'type'=>'new','status'=>'Paid','amount'=>'156.00','pay_time'=>$now]);
Db::name('order_item')->insert(['order_id'=>8199,'client_id'=>8199,'type'=>'host','host_id'=>8299,'amount'=>'156.00']);
AutoGrade::onOrder(['id'=>8199]);
Db::name('refund_record')->insert(['id'=>8199,'order_id'=>0,'host_id'=>8299,'client_id'=>8199,'status'=>'Pending',
    'refund_type'=>'addon','amount'=>'60.00','refund_credit'=>'20.00','refund_gateway'=>'40.00']);
check(AutoGrade::netSpend(8199)==='156.00' && Grades::client(8199)['data']['grade_id']===8101,'pending instance refund keeps tier');
Db::name('refund_record')->where('id',8199)->update(['status'=>'Refunded']);
check(AutoGrade::netSpend(8199)==='96.00','completed instance refund subtracts credit plus gateway once');
$entry=(new ReflectionClass(\addon\six_customer_grade\SixCustomerGrade::class))->newInstanceWithoutConstructor();
foreach ([1,2] as $attempt) $entry->afterHostRefund(['host_id'=>8299,'amount'=>'999.00']);
check(!Db::name('addon_six_customer_grade_client')->where('client_id',8199)->find(),'replayed host event removes ineligible tier using core data');
Db::name('order')->insert(['id'=>8200,'client_id'=>8199,'type'=>'renew','status'=>'Paid','amount'=>'30.00','pay_time'=>$now]);
Db::name('order_item')->insert(['order_id'=>8200,'client_id'=>8199,'type'=>'renew','host_id'=>8299,'amount'=>'30.00']);
Db::name('refund_record')->insert(['order_id'=>8199,'host_id'=>8299,'client_id'=>8181,'status'=>'Refunded',
    'refund_type'=>'addon','amount'=>'20.00','refund_credit'=>'20.00']);
check(AutoGrade::netSpend(8199)==='126.00','same host on renewal does not duplicate refund or cross customers');
Db::name('order')->insert(['id'=>8201,'client_id'=>8199,'type'=>'new','status'=>'Refunded','amount'=>'150.00','pay_time'=>$now]);
foreach ([8301=>'100.00',8302=>'50.00'] as $hostId=>$amount) {
    Db::name('order_item')->insert(['order_id'=>8201,'client_id'=>8199,'type'=>'host','host_id'=>$hostId,'amount'=>$amount]);
}
AutoGrade::onOrder(['id'=>8201]);
$expiry=$now+7200;
Db::name('addon_six_customer_grade_client')->where('client_id',8199)->update(['expires_at'=>$expiry]);
Db::name('refund_record')->insert(['order_id'=>8201,'host_id'=>8301,'client_id'=>8199,'status'=>'Refunded',
    'refund_type'=>'order','amount'=>'40.00','refund_credit'=>'40.00']);
Db::name('refund_record')->insert(['order_id'=>8201,'host_id'=>8302,'client_id'=>8199,'status'=>'Refunded',
    'refund_type'=>'addon','amount'=>'50.00','refund_credit'=>'50.00']);
$entry->afterHostRefund(['host_id'=>8302]);
check(AutoGrade::netSpend(8199)==='186.00' && Grades::client(8199)['data']['grade_id']===8101
    && (int)Db::name('addon_six_customer_grade_client')->where('client_id',8199)->value('expires_at')===$expiry,
    'combined order and instance refunds on separate items downgrade without extending expiry');
