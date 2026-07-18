# 支付宝账单流水拉取（多语言实现）

基于支付宝开放平台的**账单/流水拉取参考实现**，重点是**实时流水**接口，并提供 **PHP / Python / Node.js / Java** 多种语言/框架的实现。核心逻辑（RSA2 签名 + 网关调用 + 翻页解析）与语言无关，可移植到任意技术栈。

- **实时流水**：企业码 EC「交易账单批量查询」`alipay.commerce.ec.jointaccountbill.detail.batchquery`，可查当天截至当前时刻的账单，**无 T+1 限制**。
- **历史对账单**：`alipay.data.dataservice.bill.downloadurl.query`，返回账单 zip 下载 URL（T+1）。

完整接口说明见 [`docs/支付宝实时流水拉取接口文档.md`](docs/支付宝实时流水拉取接口文档.md)。

> ⚠️ **安全声明**：本仓库仅包含实现代码与文档，**不含任何真实的 AppID、企业ID、密钥或数据库凭据**。所有敏感信息都从运行时配置读取，请勿将真实密钥提交到仓库。

---

## 多语言实现

| 语言 | 文件 | 依赖 | 说明 |
|------|------|------|------|
| **PHP** | [`php/AlipayClient.php`](php/AlipayClient.php) | `openssl` `curl` `zip` | 完整实现：实时流水 + 历史对账单 + CSV 解析 + 入库 + 退款关联 |
| **Python** | [`python/alipay_realtime.py`](python/alipay_realtime.py) | `cryptography` | 实时流水拉取，返回结构化账单（不含入库） |
| **Node.js** | [`nodejs/alipayRealtime.js`](nodejs/alipayRealtime.js) | 仅内置模块 | 实时流水拉取，返回结构化账单（不含入库） |
| **Java** | [`java/AlipayRealtimeClient.java`](java/AlipayRealtimeClient.java) | `org.json` | 实时流水拉取，返回结构化账单（不含入库） |

> PHP 版是从生产系统剥离的完整实现（含入库/退款关联等业务）；Python / Node.js / Java 版聚焦“**调接口 + 验签 + 返回结构化账单**”，落库部分交给你自己的框架（Django、Flask、FastAPI、Express、Nest、Spring Boot、Laravel、ThinkPHP…）。

---

## 通用流程（任何语言都一样）

```
1. 组装公共参数（app_id/method/format/charset/sign_type/timestamp/version）
2. 组装 biz_content（enterprise_id + biz_scene + 时间窗 + 分页）
3. RSA2 签名：剔除空值 → key 升序 → k=v& 拼接 → SHA256 私钥签名 → base64
4. POST 到网关（application/x-www-form-urlencoded）
5. 解析响应节点，判断 code==10000，取 bill_list
6. 按 has_next_page 翻页，直到无更多数据
7. （可选）用支付宝公钥验签
```

只要遵循以上步骤，用 Go、C#、Ruby、Rust、Kotlin 等任何语言都能实现。

---

## 环境 / 前置准备（支付宝开放平台）

1. 创建自研应用，获取 **AppID**。
2. 生成 **RSA2** 应用公私钥，上传应用公钥，换取**支付宝公钥**。
3. 实时流水额外要求：应用挂载「**企业码 / 因公付**」产品包，完成企业入驻签约，取得**企业ID（enterprise_id）**。
4. `signcustomer` 资金账单自研应用免签约即可拉；`trade` 业务账单需签约「当面付」。

配置示例见 [`config/alipay_config.example.php`](config/alipay_config.example.php)（占位符，**切勿提交真实值**）。

---

## 快速开始

### PHP

```php
$client = new \App\Core\AlipayClient([
    'app_id'               => 'YOUR_APP_ID',
    'merchant_private_key' => 'YOUR_APP_PRIVATE_KEY',
    'alipay_public_key'    => 'ALIPAY_PUBLIC_KEY',
    'enterprise_id'        => 'YOUR_ENTERPRISE_ID',
]);
$result = $client->syncTodayBills('YOUR_ENTERPRISE_ID');   // 实时
$hist   = $client->syncBillsForDate('2026-07-17', 'signcustomer');  // 历史 T+1
```
> PHP 版依赖宿主项目的 `App\Core\DB` 门面与 `purchase_flows` 表，移植时替换为你自己的 ORM/表即可。

### Python

```bash
pip install cryptography
```
```python
from alipay_realtime import AlipayRealtimeClient

client = AlipayRealtimeClient(
    app_id="YOUR_APP_ID",
    merchant_private_key="YOUR_APP_PRIVATE_KEY",
    alipay_public_key="ALIPAY_PUBLIC_KEY",
)
bills = client.fetch_today_bills("YOUR_ENTERPRISE_ID")   # 返回 list[dict]
```

### Node.js

```js
const { AlipayRealtimeClient } = require('./alipayRealtime');

const client = new AlipayRealtimeClient({
  appId: 'YOUR_APP_ID',
  merchantPrivateKey: 'YOUR_APP_PRIVATE_KEY',
  alipayPublicKey: 'ALIPAY_PUBLIC_KEY',
});
const bills = await client.fetchTodayBills('YOUR_ENTERPRISE_ID');
```

### Java

```xml
<!-- Maven: 仅解析响应 JSON 需要 -->
<dependency><groupId>org.json</groupId><artifactId>json</artifactId><version>20240303</version></dependency>
```
```java
AlipayRealtimeClient client = new AlipayRealtimeClient("YOUR_APP_ID", "YOUR_APP_PRIVATE_KEY");
List<AlipayRealtimeClient.Bill> bills = client.fetchTodayBills("YOUR_ENTERPRISE_ID");
```

各语言返回的账单结构统一：`trade_no`（订单号）、`fund_flow_no`（唯一账单号，去重键）、`amount`、`direction`（income/expense）、`is_refund`、`subject`、`trade_time`。落库到你自己的表即可。

---

## 关键技术点（跨语言通用）

- **RSA2 签名**：剔除空值 → key 升序 → `k=v&...` 拼接（value 不 URL 编码）→ SHA256 私钥签名 → base64。剔除空值是能否验签通过的关键。
- **响应验签**：从**原始 JSON 文本**按大括号配对提取响应节点子串再验签，不能 `decode` 后重新 `encode`（PHP 版已实现，其它语言可参照）。
- **密钥格式**：应用私钥支持 PKCS#1 / PKCS#8；PHP/Python 版自动识别与补 PEM 头尾，Java 版按 PKCS#8 加载。
- **实时时间窗**：`start_date = 当天 00:00:00`，`end_date = 当前时刻`，`page_size` 上限 20，按 `has_next_page` 翻页。
- **金额/时间容错**：金额去千分位逗号；`biz_date` 支持 `yyyy-MM-dd HH:mm:ss` 与毫秒时间戳两种。

详见 [接口文档](docs/支付宝实时流水拉取接口文档.md)。

---

## 目录结构

```
.
├── README.md
├── LICENSE
├── .gitignore
├── php/
│   └── AlipayClient.php                   # PHP 完整实现（实时 + 历史 + 入库）
├── python/
│   └── alipay_realtime.py                 # Python 实时流水实现
├── nodejs/
│   └── alipayRealtime.js                  # Node.js 实时流水实现
├── java/
│   └── AlipayRealtimeClient.java          # Java 实时流水实现
├── config/
│   └── alipay_config.example.php          # 配置示例（占位符，无真实凭据）
└── docs/
    └── 支付宝实时流水拉取接口文档.md         # 完整接口说明
```

---

## 免责声明

本项目为技术参考实现，接口名、参数与字段以[支付宝开放平台官方文档](https://opendocs.alipay.com/)为准。使用者需自行遵守支付宝开放平台协议与相关法律法规，妥善保管密钥凭据。

## License

MIT
