<?php
/** Read-only grade data preflight. No customer names, addresses or credentials leave this process. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || count($argv)!==2) { fwrite(STDERR,"Usage: php tools/inspect-history.php /absolute/path/to/v10\n"); exit(2); }
$root=realpath($argv[1]);
if (!$root || !is_file($root.'/vendor/autoload.php') || !is_file($root.'/config.php') || !is_file($root.'/config/database.php')) { fwrite(STDERR,"V10 root with vendor and native database config required\n"); exit(2); }
require $root.'/config.php';
require $root.'/vendor/autoload.php';
try {
    $native=require $root.'/config/database.php';
    $connection=$native['connections']['mysql'];
    $prefix=(string)$connection['prefix'];
    if (!preg_match('/^[A-Za-z0-9_]*$/D',$prefix)) throw new RuntimeException('Invalid table prefix');
    $dsn='mysql:host='.$connection['hostname'].';port='.$connection['hostport'].';dbname='.$connection['database'].';charset='.$connection['charset'];
    $pdo=new PDO($dsn,$connection['username'],$connection['password'],[PDO::ATTR_TIMEOUT=>5]);
    $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $pdo->exec('SET TRANSACTION READ ONLY'); $pdo->beginTransaction();
    $current=['addon_six_customer_grade','addon_six_customer_grade_product','addon_six_customer_grade_client','addon_six_customer_grade_application'];
    $tables=$pdo->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN (?,?,?,?,?)');
    $tables->execute(array_map(static function($name) use ($prefix){return $prefix.$name;},array_merge($current,['client'])));
    $names=$tables->fetchAll(PDO::FETCH_COLUMN);
    $has=static function(string $suffix) use($names,$prefix):bool { return in_array($prefix.$suffix,$names,true); };
    $table=static function(string $suffix) use($prefix):string { return '`'.$prefix.$suffix.'`'; };
    $sampleIds=static function(string $key,string $query) use($pdo,&$out):void {
        $count=$pdo->query('SELECT COUNT(*) FROM ('.$query.') candidates');
        $rows=$pdo->query($query.' LIMIT 100');
        $out[$key.'_count']=(int)$count->fetchColumn();
        $out[$key]=$rows->fetchAll(PDO::FETCH_COLUMN);
    };
    $out=['current_tables'=>[]];
    foreach ($current as $suffix) $out['current_tables'][$suffix]=$has($suffix) ? (int)$pdo->query('SELECT COUNT(*) FROM '.$table($suffix))->fetchColumn() : null;
    if ($has('addon_six_customer_grade_client') && $has('addon_six_customer_grade')) {
        $query='SELECT a.client_id FROM '.$table('addon_six_customer_grade_client').' a LEFT JOIN '.$table('addon_six_customer_grade').' g ON g.id=a.grade_id WHERE g.id IS NULL OR g.status<>1 ORDER BY a.client_id';
        $sampleIds('missing_or_inactive_grade_client_ids',$query);
    }
    if ($has('addon_six_customer_grade_client') && $has('client')) {
        $query='SELECT a.client_id FROM '.$table('addon_six_customer_grade_client').' a LEFT JOIN '.$table('client').' c ON c.id=a.client_id WHERE c.id IS NULL ORDER BY a.client_id';
        $sampleIds('missing_native_client_ids',$query);
    }
    if ($has('addon_six_customer_grade_product')) {
        $query='SELECT grade_id,product_id FROM '.$table('addon_six_customer_grade_product').' WHERE discount_percent<0 OR discount_percent>100 ORDER BY grade_id,product_id';
        $out['invalid_discount_links']=$pdo->query($query)->fetchAll(PDO::FETCH_ASSOC);
    }
    $pdo->rollBack(); echo json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),"\n";
} catch(Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR,"Read-only inspection failed: ".get_class($e)."\n"); exit(1);
}
