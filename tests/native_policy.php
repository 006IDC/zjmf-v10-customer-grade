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

