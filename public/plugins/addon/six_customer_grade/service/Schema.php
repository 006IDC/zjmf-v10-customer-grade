<?php
namespace addon\six_customer_grade\service;

use think\facade\Db;

final class Schema
{
    public static function table(string $name): string
    {
        $table = Db::name($name)->getTable();
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $table)) {
            throw new \RuntimeException('Invalid configured table prefix');
        }
        return '`'.$table.'`';
    }

    public static function install(): void
    {
        $tables = [];
        foreach (['addon_six_customer_grade', 'addon_six_customer_grade_product',
            'addon_six_customer_grade_client', 'addon_six_customer_grade_application', 'addon_six_customer_grade_group'] as $name) {
            $tables['`'.$name.'`'] = self::table($name);
        }
        foreach ([
            "CREATE TABLE IF NOT EXISTS `addon_six_customer_grade` (
              `id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '记录编号',
              `name` varchar(100) NOT NULL COMMENT '等级名称',
              `status` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '状态',
              `create_time` int unsigned NOT NULL COMMENT '创建时间',
              `update_time` int unsigned NOT NULL COMMENT '更新时间',
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `addon_six_customer_grade_product` (
              `grade_id` int unsigned NOT NULL COMMENT '等级编号',
              `product_id` int unsigned NOT NULL COMMENT '商品编号',
              `discount_percent` decimal(5,2) NOT NULL COMMENT '新购优惠比例（百分比）',
              PRIMARY KEY (`grade_id`,`product_id`),
              KEY `product_id` (`product_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `addon_six_customer_grade_client` (
              `client_id` int unsigned NOT NULL COMMENT '客户编号',
              `grade_id` int unsigned NOT NULL COMMENT '等级编号',
              `update_time` int unsigned NOT NULL COMMENT '更新时间',
              PRIMARY KEY (`client_id`),
              KEY `grade_id` (`grade_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `addon_six_customer_grade_group` (
              `grade_id` int unsigned NOT NULL,
              `group_id` int unsigned NOT NULL,
              `discount_type` varchar(8) NOT NULL DEFAULT 'percent',
              `discount_percent` decimal(5,2) NOT NULL DEFAULT 0,
              `fixed_discount` decimal(12,2) NOT NULL DEFAULT 0,
              PRIMARY KEY (`grade_id`,`group_id`), KEY `group_id` (`group_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `addon_six_customer_grade_application` (
              `order_item_id` int unsigned NOT NULL COMMENT '订单明细编号',
              `order_id` int unsigned NOT NULL COMMENT '订单编号',
              `client_id` int unsigned NOT NULL COMMENT '客户编号',
              `grade_id` int unsigned NOT NULL COMMENT '等级编号',
              `discount_amount` decimal(12,2) NOT NULL COMMENT '抵扣金额',
              `create_time` int unsigned NOT NULL COMMENT '创建时间',
              PRIMARY KEY (`order_item_id`),
              KEY `order_id` (`order_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ] as $sql) {
            Db::execute(strtr($sql, $tables));
        }
        $columns = Db::query('SHOW COLUMNS FROM '.self::table('addon_six_customer_grade'));
        $names = array_column($columns, 'Field');
        if (!in_array('color', $names, true)) Db::execute('ALTER TABLE '.self::table('addon_six_customer_grade')." ADD COLUMN `color` char(7) NOT NULL DEFAULT '#2374c6'");
        if (!in_array('remark', $names, true)) Db::execute('ALTER TABLE '.self::table('addon_six_customer_grade')." ADD COLUMN `remark` varchar(200) NOT NULL DEFAULT ''");
        $productColumns = array_column(Db::query('SHOW COLUMNS FROM '.self::table('addon_six_customer_grade_product')), 'Field');
        if (!in_array('discount_type',$productColumns,true)) Db::execute('ALTER TABLE '.self::table('addon_six_customer_grade_product')." ADD COLUMN `discount_type` varchar(8) NOT NULL DEFAULT 'percent'");
        if (!in_array('fixed_discount',$productColumns,true)) Db::execute('ALTER TABLE '.self::table('addon_six_customer_grade_product')." ADD COLUMN `fixed_discount` decimal(12,2) NOT NULL DEFAULT 0");
    }
}
