<?php
/** Synthetic database tests. Native price/amount APIs are explicit test doubles. */
namespace {
    $vendor = getenv('V10_VENDOR');
    if (!$vendor || !is_file($vendor.'/autoload.php')) {
        fwrite(STDERR, "Provide V10_VENDOR pointing to a ThinkPHP vendor directory.\n");
        exit(2);
    }
    require $vendor.'/autoload.php';
}
namespace app\common\model {
    final class ProductModel extends \think\Model {
        protected $name = 'product';
        public static $amount = '100.00';
        public static $partial = false;
        public function productCalculatePrice($input) {
            $qty = (int)$input['qty'];
            $discount = \addon\six_customer_grade\service\Grades::quote([
                'client_id'=>101, 'product_id'=>$input['product_id'],
                'scene'=>'host', 'amount'=>self::$amount,
            ]);
            // V10 quotes renewal alongside the first term even on a new order.
            \addon\six_customer_grade\service\Grades::quote([
                'client_id'=>101, 'product_id'=>$input['product_id'],
                'scene'=>'renew', 'amount'=>self::$amount,
            ]);
            $unit = $discount['data']['discount'] ?? '0.00';
            $gradeTotal=bcmul($unit, (string)($qty-(self::$partial && $qty>1 ? 1 : 0)), 2);
            return ['status'=>200, 'data'=>[
                'price'=>bcmul(self::$amount, (string)$qty, 2),
                'discount'=>$unit,
                'price_client_level_discount'=>$gradeTotal,
                'price_total'=>bcsub(bcmul(self::$amount, (string)$qty, 2),$gradeTotal,2),
            ]];
        }
    }
    final class OrderModel {
        public static $calls = 0;
        public function updateAmount($input) {
            self::$calls++;
            $row = \think\facade\Db::name('order')->where('id', $input['id'])->find();
            \think\facade\Db::name('order')->where('id', $input['id'])
                ->update(['amount'=>bcadd($row['amount'], $input['amount'], 2)]);
            return ['status'=>200];
        }
    }
}
namespace {
    use addon\six_customer_grade\service\Grades;
    use addon\six_customer_grade\service\Schema;
    use think\facade\Db;

    $vendor = getenv('V10_VENDOR');
    $dsn = getenv('V10_TEST_DSN');
    if (!$vendor || !$dsn || !preg_match('/dbname=(v10_public_[a-z0-9_]+)(?:;|$)/D', $dsn)) {
        fwrite(STDERR, "Provide V10_VENDOR and V10_TEST_DSN for a disposable v10_public_* database.\n");
        exit(2);
    }
    require_once $vendor.'/topthink/framework/src/helper.php';
    $app = new think\App();
    $db = new think\DbManager();
    $db->setConfig(['default'=>'mysql', 'connections'=>['mysql'=>[
        'type'=>'mysql', 'dsn'=>$dsn, 'username'=>getenv('V10_TEST_USER') ?: 'root',
        'password'=>getenv('V10_TEST_PASSWORD') ?: '', 'prefix'=>'fixture_',
        'fields_strict'=>true, 'auto_timestamp'=>false,
    ]]]);
    $app->instance('db', $db);
    think\Model::setEvent($app->event);
    foreach (['Schema', 'Grades', 'Quote', 'AutoGrade'] as $name) {
        require __DIR__.'/../public/plugins/addon/six_customer_grade/service/'.$name.'.php';
    }
    foreach (['plugin','plugin_hook','product','client','order','order_item','host',
        'addon_six_customer_grade','addon_six_customer_grade_product',
        'addon_six_customer_grade_client','addon_six_customer_grade_application',
        'addon_six_customer_grade_group','addon_six_customer_grade_policy',
        'addon_six_customer_grade_tier','addon_six_customer_grade_renew_host',
        'addon_six_customer_grade_auto_event','addon_six_customer_grade_auto_block'] as $table) {
        Db::execute('DROP TABLE IF EXISTS `fixture_'.$table.'`');
    }
    foreach ([
        'plugin'=>'id INT PRIMARY KEY AUTO_INCREMENT, module VARCHAR(20), name VARCHAR(100), status INT',
        'plugin_hook'=>'module VARCHAR(20), plugin VARCHAR(100), name VARCHAR(100), status INT',
        'product'=>'id INT PRIMARY KEY, name VARCHAR(100) NOT NULL DEFAULT \'\', hidden INT, product_id INT, product_group_id INT NOT NULL DEFAULT 0',
        'client'=>'id INT PRIMARY KEY',
        'order'=>'id INT PRIMARY KEY, client_id INT, type VARCHAR(20), status VARCHAR(20), amount DECIMAL(12,2)',
        'order_item'=>'id INT PRIMARY KEY, order_id INT, client_id INT, host_id INT, product_id INT, type VARCHAR(20)',
        'host'=>'id INT PRIMARY KEY, is_sub INT NOT NULL DEFAULT 0',
    ] as $table=>$columns) {
        Db::execute('CREATE TABLE `fixture_'.$table.'` ('.$columns.') ENGINE=InnoDB');
    }
    Schema::install();
    Schema::install();
    $checks = 0;
    function check($yes, $label) {
        global $checks;
        if (!$yes) throw new RuntimeException($label);
        $checks++;
    }
    function get_client_id() { return 101; }
    $app->http->name('home');
    Db::name('product')->insertAll([
        ['id'=>201,'hidden'=>0,'product_id'=>0], ['id'=>202,'hidden'=>1,'product_id'=>0],
    ]);
    Db::name('client')->insert(['id'=>101]);
    check(Db::name('addon_six_customer_grade')->count() === 0, 'fresh install must be empty');
    $input = ['name'=>'Fixture grade','status'=>1,'products'=>[['product_id'=>201,'discount_percent'=>'10.00']]];
    $saved = Grades::save($input);
    check($saved['status'] === 200, 'create grade');
    $id = $saved['data']['id'];
    $links = Db::name('addon_six_customer_grade_product')->where('grade_id',$id)->select()->toArray();
    Db::name('product')->where('id',201)->update(['hidden'=>1]);
    check(Grades::save(['status'=>0],$id)['status'] === 200, 'can disable after product hidden');
    check(Grades::save(['status'=>1],$id)['status'] === 400, 'cannot enable hidden product');
    check(Grades::listing()['data']['list'][0]['status'] == 0, 'invalid reactivation leaves grade disabled');
    Db::name('product')->where('id',201)->update(['hidden'=>0]);
    check(Grades::save(['status'=>1],$id)['status'] === 200, 'can enable valid grade');
    check(Db::name('addon_six_customer_grade_product')->where('grade_id',$id)->select()->toArray() === $links, 'status keeps product rows');
    check(Grades::grant(101, $id)['status'] === 200, 'assign customer');
    check(Grades::client(101)['data']['grade_id'] === $id, 'assignment persists');
    $event = ['client_id'=>101,'product_id'=>201,'scene'=>'host','amount'=>'99.99'];
    check(Grades::quote($event)['data']['discount'] === '9.99', 'round down to cents');
    check(Grades::quote(array_replace($event,['scene'=>'renew']))['status'] === 400, 'renewal outside scope');
    check(Grades::quote(array_replace($event,['client_id'=>102]))['status'] === 400, 'foreign client rejected');
    check(Grades::quote(array_replace($event,['amount'=>'0']))['status'] === 400, 'zero quote not discounted');
    check(Grades::save(array_replace($input,['products'=>[['product_id'=>202,'discount_percent'=>'10']]]))['status'] === 400, 'hidden product rejected');
    check(Grades::save(array_replace($input,['products'=>[['product_id'=>201,'discount_percent'=>'100']]]))['status'] === 400, 'full amount rejected');
    Db::name('plugin')->insert(['module'=>'addon','name'=>'SixClientLevel','status'=>1]);
    check(Grades::listing()['data']['competing_provider'] === '' && Grades::quote($event)['status'] === 200,
        'a stale retired identity is not an active V10 grade provider');
    Db::name('plugin')->insert(['module'=>'addon','name'=>'IdcsmartClientLevel','status'=>1]);
    check(Grades::listing()['data']['competing_provider'] === 'IdcsmartClientLevel', 'admin sees active grade provider');
    check(Grades::quote($event)['status'] === 400, 'registered competing provider yields without hook');
    check(Grades::before(['client_id'=>101,'cart'=>[['product_id'=>201,'qty'=>1,'config_options'=>[]]]])['status'] === 200,
        're-enabled competing provider cannot block checkout');
    check(Grades::grant(101,$id)['status'] === 400, 'conflicting assignment rejected');
    check(Grades::save($input,$id)['status'] === 400, 'conflicting activation rejected');
    Db::name('plugin')->where('name','IdcsmartClientLevel')->update(['status'=>0]);
    Db::name('plugin')->insert(['module'=>'addon','name'=>'AnotherGrade','status'=>1]);
    Db::name('plugin_hook')->insert(['module'=>'addon','plugin'=>'AnotherGrade','name'=>'client_discount_by_amount','status'=>1]);
    check(Grades::quote($event)['status'] === 200, 'unrelated discount hook does not disable grade');
    Db::name('plugin')->where('name','AnotherGrade')->update(['status'=>0]);
    $orderInput = ['client_id'=>101,'cart'=>[['product_id'=>201,'qty'=>2,'config_options'=>[]]]];
    check(Grades::before($orderInput)['status'] === 200, 'new purchase plan');
    Db::name('addon_six_customer_grade_policy')->insert(['id'=>1,'renew_enabled'=>1]);
    check(Grades::quote(array_replace($event,['scene'=>'renew']))['status'] === 200, 'renewal enabled');
    check(Grades::before($orderInput)['status'] === 200, 'renewal quote cannot veto a new purchase');
    $pair=Grades::captureNativeQuote(['product_id'=>201,'qty'=>1,'config_options'=>[]]);
    check(count($pair['own_quotes'])===1, 'only the purchase is captured in the coupon fallback');
    Db::name('addon_six_customer_grade_policy')->where('id',1)->update(['renew_enabled'=>0]);
    Db::name('order')->insert(['id'=>301,'client_id'=>101,'type'=>'new','status'=>'Unpaid','amount'=>'200.00']);
    Db::name('order_item')->insertAll([
        ['id'=>401,'order_id'=>301,'client_id'=>101,'host_id'=>501,'product_id'=>201,'type'=>'host'],
        ['id'=>402,'order_id'=>301,'client_id'=>101,'host_id'=>502,'product_id'=>201,'type'=>'host'],
    ]);
    Db::name('host')->insertAll([['id'=>501,'is_sub'=>0],['id'=>502,'is_sub'=>0]]);
    Db::startTrans();
    try {
        Grades::after(['id'=>301]);
        Db::commit();
    } catch (Throwable $error) { Db::rollback(); throw $error; }
    check(Db::name('order')->where('id',301)->value('amount') === '180.00', 'two purchased hosts conserve discount');
    check(Db::name('addon_six_customer_grade_application')->where('order_id',301)->count() === 2, 'one application per item');
    Grades::after(['id'=>301]);
    check(app\common\model\OrderModel::$calls === 2, 'repeat after event cannot double discount');
    $parentWithChild=['client_id'=>101,'cart'=>[['product_id'=>201,'qty'=>1,'price'=>'100.00',
        'config_options'=>[],'sub_host'=>[['price'=>'10.00']]]]];
    check(Grades::before($parentWithChild)['status']===200,'native sub-host does not reject grade checkout');
    Db::name('order')->insert(['id'=>302,'client_id'=>101,'type'=>'new','status'=>'Unpaid','amount'=>'110.00']);
    Db::name('host')->insertAll([['id'=>503,'is_sub'=>0],['id'=>504,'is_sub'=>1]]);
    Db::name('order_item')->insertAll([
        ['id'=>403,'order_id'=>302,'client_id'=>101,'host_id'=>503,'product_id'=>201,'type'=>'host'],
        ['id'=>404,'order_id'=>302,'client_id'=>101,'host_id'=>504,'product_id'=>201,'type'=>'host'],
    ]);
    Grades::after(['id'=>302]);
    check(Db::name('addon_six_customer_grade_application')->where('order_id',302)->count()===1
        && Db::name('addon_six_customer_grade_application')->where('order_item_id',403)->count()===1,
        'grade applies only to native parent host, not its sub-host');
    app\common\model\ProductModel::$partial=true;
    check(Grades::before($orderInput)['status']===200,'native one-time promotion permits grade on remaining hosts');
    Db::name('order')->insert(['id'=>303,'client_id'=>101,'type'=>'new','status'=>'Unpaid','amount'=>'200.00']);
    Db::name('host')->insertAll([['id'=>505,'is_sub'=>0],['id'=>506,'is_sub'=>0]]);
    Db::name('order_item')->insertAll([
        ['id'=>405,'order_id'=>303,'client_id'=>101,'host_id'=>505,'product_id'=>201,'type'=>'host'],
        ['id'=>406,'order_id'=>303,'client_id'=>101,'host_id'=>506,'product_id'=>201,'type'=>'host'],
    ]);
    Grades::after(['id'=>303]);
    check(Db::name('addon_six_customer_grade_application')->where('order_id',303)->count()===1
        && Db::name('addon_six_customer_grade_application')->where('order_item_id',406)->count()===1,
        'first promoted host has no grade; second host receives the complete grade discount');
    app\common\model\ProductModel::$partial=false;
    $invalid = $orderInput;
    $invalid['cart'][0]['price'] = '1.00';
    check(Grades::before($invalid)['status'] === 400, 'untrusted submitted price rejected');
    check(Grades::revoke(101)['status'] === 200, 'revoke assignment');
    check(Grades::quote($event)['status'] === 400, 'revoked customer has no discount');
    echo "PASS {$checks} grade behavior checks; real MySQL-compatible storage, synthetic native price/amount APIs\n";
}
