# 10.7.5 隔离父子主机联验夹具

此目录不在公开等级插件 ZIP 内。只给本次 `/dev/shm/006idc-public-v10-remediation-20261210/10.7.5`、HTTP `127.0.0.1:18995`、MySQL `127.0.0.1:18996` 的合成环境使用。不可安装在生产站。

## 安装与运行

1. 将整个 `native_sub_host_fixture/` 上传到隔离站任务临时目录；将其中 `six_native_sub_host/` 复制到隔离站的 `public/plugins/server/six_native_sub_host/`。保持 PHP 文件内容一致。模块仅返回固定的父主机 100.00 元和一个附属主机 20.00 元，不开通云资源。
2. 注入隔离站现有 `V10_TEST_ADMIN_JWT`、`V10_TEST_CLIENT_JWT`（client 1）、`V10_TEST_BASE=http://127.0.0.1:18995`、`V10_TEST_DB_PORT=18996`。不把 JWT 写入命令、URL 或输出。先确保 client 1 原生购物车为空且已授予本插件的合成等级。
3. `php /path/to/native_sub_host_fixture/prepare.php /dev/shm/006idc-public-v10-remediation-20261210/10.7.5`。保存 stdout 的 `product_id`、`server_id`。它经原生 `POST /hgeihssx/v1/product/3/copy` 复制本地 common 商品，经原生 `PUT /hgeihssx/v1/product/{id}/server` 绑定测试模块，并经等级 API 把新商品加入 client 1 既有等级的商品范围。仅测试用的 `server` 配置行由脚本插入隔离数据库，原因是原生首次创建接口还会调用独立授权接口；不伪造 ProductModel 或订单行。
4. 将上述两 ID 分别设为 `V10_TEST_SUB_PRODUCT_ID`、`V10_TEST_SUB_SERVER_ID`，再运行 `php /path/to/native_sub_host_fixture/assert.php /dev/shm/006idc-public-v10-remediation-20261210/10.7.5`。脚本先报价、原生加购 2 件、原生创建/定向发放 1.00 元代金券，再经公开券 checkout 结算。最后只读回查 2 个父主机、2 个 `is_sub=1` 附属主机、等级只归属两条父订单项、代金券只抵父订单项和订单金额守恒 `240.00-20.00-1.00=219.00`。

`assert.php` 每次运行都创建一张合成券和一笔待付款订单，不能对同一非空购物车重跑。它不支付订单、不调用真实邮件或云商。父子关系的原生事实是 `host.is_sub`、同一订单及子项创建次序；这项测试不宣称测试模块提供了商用云产品开通或自有父子映射表。只有主 Agent 在真实隔离 10.7.5 站执行并回读结果后，才能把附属主机路径记为通过。

原生合同：`ModuleLogic::cartCalculatePrice` 调 `server\<module>\<Class>::cartCalculatePrice`；`CartModel` 使用返回的 `data.sub_host` 累加金额、创建 `host.is_sub=1` 与订单项；`ProductModel::settle` 亦消费相同字段。对应官方 10.7.5 文件：`app/common/logic/ModuleLogic.php:597-630`、`app/home/model/CartModel.php:650-695,963-1059`、`app/common/model/ProductModel.php:1638-1692,1939-2032`。
