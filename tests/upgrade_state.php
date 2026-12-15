<?php
// Run the actual upgrade with a synthetic registry. Unexpected writes fail the test.
namespace app\common\lib { class Plugin {} }
namespace think\facade {
    final class Db
    {
        public static $registry;
        private $table;
        private $filters = [];
        public static function name($table)
        {
            if (!in_array($table,['plugin','plugin_hook'],true) && strpos($table, 'addon_six_customer_grade') !== 0) throw new \RuntimeException('Upgrade accessed navigation or registry');
            $query = new self();
            $query->table = $table;
            return $query;
        }
        public static $hooks = [];
        public static function transaction($callback) { return $callback(); }
        public function lock($lock) { return $this; }
        public function where($key, $value=null) {
            if (is_array($key)) $this->filters=$key;
            else $this->filters[$key]=$value;
            return $this;
        }
        public static $legacyHook = true;
        public function delete() {
            if ($this->table !== 'plugin_hook' || $this->filters !== [
                'module'=>'addon', 'plugin'=>'SixCustomerGrade', 'name'=>'six_grade_discount_at_payment',
            ]) throw new \RuntimeException('Unsafe hook removal');
            $removed = self::$legacyHook;
            self::$legacyHook = false;
            return (int) $removed;
        }
        public function insert($row) {
            if ($this->table !== 'plugin_hook' || $row['plugin'] !== self::$registry['name']
                || $row['status'] !== self::$registry['status'] || isset(self::$hooks[$row['name']]))
                throw new \RuntimeException('Unexpected hook write');
            self::$hooks[$row['name']]=$row;
        }
        public function value($field)
        {
            if ($this->table === 'plugin_hook') return isset(self::$hooks[$this->filters['name']]) ? 1 : null;
            if ($this->table !== 'plugin' || $this->filters['name'] !== self::$registry['name']) return null;
            return self::$registry[$field];
        }
        public function getTable() { return 'test_' . $this->table; }
        public static function query($sql) { return [['Field'=>'id'],['Field'=>'name'],['Field'=>'status']]; }
        public static function execute($sql, $params = [])
        {
            if (!preg_match('/^(?:CREATE TABLE IF NOT EXISTS|ALTER TABLE)\b/i', ltrim($sql))
                || strpos($sql, 'addon_six_customer_grade') === false) {
                throw new \RuntimeException('Unexpected upgrade SQL');
            }
        }
    }
}
namespace {
    use think\facade\Db;
    function config($key) { return 'test_'; }
    require __DIR__ . '/../public/plugins/addon/six_customer_grade/service/Schema.php';
    require __DIR__ . '/../public/plugins/addon/six_customer_grade/service/Grades.php';
    require __DIR__ . '/../public/plugins/addon/six_customer_grade/SixCustomerGrade.php';

    $plugin = new \addon\six_customer_grade\SixCustomerGrade();
    foreach ([0, 1] as $enabled) {
        Db::$legacyHook = true;
        Db::$hooks=[];
        $custom = ['custom' => 'site-specific'];
        $expected = ['id' => 7, 'name' => 'SixCustomerGrade', 'version' => '1.1.3',
            'status' => $enabled, 'config' => json_encode($custom)];
        Db::$registry = $expected;
        for ($pass = 0; $pass < 2; $pass++) {
            if ($plugin->upgrade() !== true || Db::$legacyHook || array_keys(Db::$hooks) !== ['clientarea_view_append','after_host_refund',
                'order_paid', 'after_order_refund', 'five_minute_cron'] || Db::$registry !== $expected) {
                throw new RuntimeException('Upgrade changed status or custom settings');
            }
        }
    }
    $home=['page_type'=>'home','view_html'=>'home','public_themes'=>'pc/default'];
    $account=['page_type'=>'clientarea_index','view_html'=>'account','public_themes'=>'pc/default'];
    foreach ([$home,$account] as $page) {
        $assets=$plugin->clientareaViewAppend($page);
        if (strpos($assets['body'] ?? '', 'data-six-grade-id="7"')===false
            || strpos($assets['head'] ?? '', 'badge.css')===false) throw new RuntimeException('wrong clientarea target');
        foreach (['public_themes'=>'mobile/default','page_type'=>'clientarea_plugin','view_html'=>'login'] as $key=>$other) {
            if ($plugin->clientareaViewAppend([$key=>$other]+$page)!==[]) throw new RuntimeException('wrong view');
        }
    }
    echo "PASS enabled and disabled upgrades preserve configuration\n";
}
