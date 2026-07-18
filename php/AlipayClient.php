<?php
namespace App\Core;

/**
 * 支付宝开放平台 API 客户端
 *
 * 来源:基于已在生产环境验证可用的参考实现适配。
 * 适配:命名空间 App\Core、使用本项目 DB 门面、写入 purchase_flows 表。
 *
 * 功能:
 *   1. RSA2 签名 / 验签
 *   2. alipay.data.dataservice.bill.downloadurl.query — 查询账单下载 URL
 *   3. 下载并解析账单 CSV(zip 包)
 *   4. 入库到 purchase_flows
 *
 * 使用要求:
 *   - PHP 7.4+ 启用 openssl(RSA2 签名)
 *   - 启用 zip(解压账单)
 *   - 启用 curl(发起 HTTPS 请求)
 *
 * 接入步骤:
 *   1. 支付宝开放平台创建自研应用,获取 AppID
 *   2. 生成 RSA2 应用公私钥
 *   3. 上传应用公钥到支付宝,获取支付宝公钥
 *   4. 默认 signcustomer 账户账单无需签约;trade 业务账单需要签约「当面付」
 */
class AlipayClient
{
    private $appId;
    private $merchantPrivateKey;
    private $alipayPublicKey;
    private $gatewayUrl;
    private $signType;
    private $charset = 'utf-8';
    private $version = '1.0';
    private $format  = 'JSON';

    public function __construct(array $cfg)
    {
        // 兼容旧字段名 private_key 与新字段名 merchant_private_key
        $priv = $cfg['merchant_private_key'] ?? $cfg['private_key'] ?? '';
        $pub  = $cfg['alipay_public_key']    ?? '';
        if (empty($cfg['app_id']) || empty($priv) || empty($pub)) {
            throw new \RuntimeException('支付宝配置不完整（AppID / 应用私钥 / 支付宝公钥 必填）');
        }
        $this->appId = $cfg['app_id'];
        $this->merchantPrivateKey = $this->normalizePrivateKey($priv);
        $this->alipayPublicKey    = $this->normalizePublicKey($pub);
        $this->gatewayUrl = $cfg['gateway_url'] ?? 'https://openapi.alipay.com/gateway.do';
        $this->signType   = $cfg['sign_type'] ?? 'RSA2';

        $privCheck = @openssl_pkey_get_private($this->merchantPrivateKey);
        if ($privCheck === false) {
            throw new \RuntimeException('应用私钥格式无效:OpenSSL 无法加载。请确认填入的是「应用私钥」(PKCS#1 或 PKCS#8 均可),不要错填成支付宝公钥或应用公钥。OpenSSL 错误: ' . trim((string)openssl_error_string()));
        }
        $pubCheck = @openssl_pkey_get_public($this->alipayPublicKey);
        if ($pubCheck === false) {
            throw new \RuntimeException('支付宝公钥格式无效:OpenSSL 无法加载。请确认填入的是「支付宝公钥」(以 MII 开头的 base64),不要错填成应用公钥。OpenSSL 错误: ' . trim((string)openssl_error_string()));
        }
    }

    /**
     * 查询商家账单下载 URL
     *
     * @param string $billType 'trade' 业务收支明细 / 'signcustomer' 账户收支明细
     * @param string $billDate 'yyyy-MM-dd' 日账单 / 'yyyy-MM' 月账单
     */
    public function queryBillDownloadUrl(string $billType, string $billDate): string
    {
        $bizContent = json_encode([
            'bill_type' => $billType,
            'bill_date' => $billDate,
        ], JSON_UNESCAPED_UNICODE);

        $params = $this->buildCommonParams('alipay.data.dataservice.bill.downloadurl.query');
        $params['biz_content'] = $bizContent;
        $params['sign'] = $this->sign($params);

        $resp = $this->httpPost($this->gatewayUrl, $params);
        $data = json_decode($resp, true);
        if (!is_array($data)) {
            $isHtml = stripos(ltrim($resp), '<!DOCTYPE') === 0 || stripos(ltrim($resp), '<html') === 0;
            if ($isHtml) {
                throw new \RuntimeException(
                    "支付宝网关返回 HTML 错误页(可能是 GBK 编码),不是 JSON。\n"
                    . "可能原因:\n"
                    . "1) 接口名拼写错误,网关无法识别\n"
                    . "2) AppID 在该网关上不存在(生产应用错走沙箱网关,或反之)\n"
                    . "3) 服务器到 " . parse_url($this->gatewayUrl, PHP_URL_HOST) . " 网络被拦截\n"
                    . "当前网关: " . $this->gatewayUrl . "\n"
                    . "返回前 200 字节: " . substr($resp, 0, 200)
                );
            }
            throw new \RuntimeException('支付宝返回非 JSON: ' . substr($resp, 0, 300));
        }
        $node = 'alipay_data_dataservice_bill_downloadurl_query_response';
        if (!isset($data[$node])) {
            if (isset($data['error_response'])) {
                $err = $data['error_response'];
                throw new \RuntimeException($this->translateAlipayError(
                    (string)($err['code'] ?? ''),
                    (string)($err['msg'] ?? ''),
                    (string)($err['sub_code'] ?? ''),
                    (string)($err['sub_msg'] ?? '')
                ));
            }
            throw new \RuntimeException('返回结构异常: ' . substr($resp, 0, 200));
        }
        $body = $data[$node];
        if (($body['code'] ?? '') !== '10000') {
            throw new \RuntimeException($this->translateAlipayError(
                (string)($body['code'] ?? ''),
                (string)($body['msg'] ?? ''),
                (string)($body['sub_code'] ?? ''),
                (string)($body['sub_msg'] ?? '')
            ));
        }

        // 验签可选,生产建议
        if (!empty($data['sign'])) {
            $signOk = $this->verifyResponse($resp, $data['sign'], $node);
            if (!$signOk) {
                throw new \RuntimeException('支付宝返回验签失败:支付宝公钥可能配置错误,或返回内容被中间环节修改');
            }
        }

        return $body['bill_download_url'] ?? '';
    }

    /**
     * 把支付宝错误码翻译成可操作的提示
     */
    private function translateAlipayError(string $code, string $msg, string $subCode, string $subMsg): string
    {
        $hints = [
            'isp.unknow-error'                 => '支付宝服务异常,请稍后重试',
            'aop.invalid-app-id'               => 'AppID 无效,请检查',
            'aop.invalid-signature'            => '签名错误。常见原因:1) 应用私钥格式错误或与 AppID 不匹配 2) 应用公钥未上传到开放平台 / 上传的与本系统配置的私钥不配对',
            'isv.invalid-signature'            => '签名错误。请确认应用公钥已正确上传到开放平台,且本系统填的「应用私钥」与之配对',
            'isv.invalid-app-id'               => 'AppID 不存在',
            'isv.missing-signature-config'     => '应用未配置签名方式,请在开放平台→应用管理→开发设置中上传应用公钥',
            'isv.no-permission'                => '应用未签约该接口能力。请到「支付宝开放平台 → 应用 → 添加能力」中签约对应能力(查询商家账单 alipay.data.dataservice.bill.downloadurl.query),签约成功后再试',
            'isv.insufficient-permission'      => '应用没有该接口权限。请在开放平台为应用添加「商家账单查询」能力',
            'isv.invalid-parameter'            => '参数错误: ' . $subMsg,
            'isv.bill-not-exist'               => '该日期暂无账单(可能当天无交易,或账单尚未生成 — 通常 T+1 凌晨可查到前一日账单)',
            'isv.invalid-bill-date'            => '账单日期不合法(支付宝要求查询历史日期,且不超过 90 天)',
            'isv.daily-limit-exceeded'         => '今日调用次数超出限额',
            'isv.app-not-online'               => '应用未上线,请在开放平台完成应用上线流程',
            'aop.no-method-error'              => '接口名错误或不存在',
            'TYPE_NOT_SUPPORTED'               => "账单类型不支持下载。常见原因:\n"
                . "1. 该日期没有任何账单数据 — 换一个肯定有交易的日期再试\n"
                . "2. 你的应用是「服务商类应用」,需要传 smid 参数\n"
                . "3. trade(业务账单)需要签约「当面付」能力才能下载\n"
                . "4. signcustomer(资金账单)需要应用为「自研」类型,且账户有效",
            'isp.bill_type_invalid'            => '账单类型参数不合法,只支持 trade 或 signcustomer',
            // v2.1.27 企业码 EC 接口错误码
            'PERMISSION_DENIED'                => '权限不足。请确认：1) 应用已挂载「企业码/因公付」产品包 2) 传入的企业ID（enterprise_id）正确，且该企业已在企业码完成入驻签约',
            'INVALID_PARAMETER'                => '参数有误: ' . ($subMsg ?: $msg) . '。请检查企业ID、日期格式（yyyy-MM-dd HH:mm:ss）',
        ];
        $key = $subCode ?: $code;
        $hint = $hints[$key] ?? '';
        $line = "支付宝接口错误 [$code" . ($subCode ? "/$subCode" : '') . "] $msg" . ($subMsg ? " - $subMsg" : '');
        if ($hint) $line .= "\n→ $hint";
        return $line;
    }

    /**
     * 下载账单 zip,解压后返回 CSV 行数组
     */
    public function downloadAndParseBill(string $url): array
    {
        $tmpZip = tempnam(sys_get_temp_dir(), 'alibill_');
        $fp = fopen($tmpZip, 'w');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fp,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $ok = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        fclose($fp);
        if (!$ok || $code !== 200) {
            @unlink($tmpZip);
            throw new \RuntimeException("下载账单失败 HTTP $code: $err");
        }

        if (!class_exists('ZipArchive')) {
            @unlink($tmpZip);
            throw new \RuntimeException('PHP 缺少 zip 扩展,请安装 ext-zip');
        }
        $zip = new \ZipArchive();
        if ($zip->open($tmpZip) !== true) {
            @unlink($tmpZip);
            throw new \RuntimeException('账单 zip 文件损坏');
        }
        $tmpDir = sys_get_temp_dir() . '/alibill_' . uniqid();
        @mkdir($tmpDir);
        $zip->extractTo($tmpDir);
        $zip->close();
        @unlink($tmpZip);

        $rows = [];
        foreach (glob("$tmpDir/*.csv") as $csv) {
            $lines = $this->readCsv($csv);
            $rows = array_merge($rows, $lines);
        }
        foreach (glob("$tmpDir/*") as $f) @unlink($f);
        @rmdir($tmpDir);
        return $rows;
    }

    /**
     * 同步指定日期的账单到 purchase_flows
     */
    public function syncBillsForDate(string $billDate, string $billType = 'signcustomer'): array
    {
        if (!in_array($billType, ['trade', 'signcustomer'], true)) {
            throw new \RuntimeException("billType 只能是 'trade' 或 'signcustomer'");
        }
        try {
            $url = $this->queryBillDownloadUrl($billType, $billDate);
        } catch (\Throwable $e) {
            throw new \RuntimeException('[步骤1: 查询下载URL] ' . $e->getMessage());
        }
        if (!$url) {
            throw new \RuntimeException('[步骤1: 查询下载URL] 支付宝未返回下载 URL,该日期可能无账单');
        }
        try {
            $rows = $this->downloadAndParseBill($url);
        } catch (\Throwable $e) {
            throw new \RuntimeException('[步骤2: 下载并解析账单] ' . $e->getMessage());
        }

        // 字段名容错:全角/半角括号、空格
        $findField = function (array $row, array $candidates) {
            foreach ($candidates as $c) {
                if (array_key_exists($c, $row) && trim((string)$row[$c]) !== '') return $row[$c];
            }
            $normalized = [];
            foreach ($row as $k => $v) {
                $nk = str_replace(['(', ')', ' ', "\t"], ['(', ')', '', ''], $k);
                $normalized[$nk] = $v;
            }
            foreach ($candidates as $c) {
                $nc = str_replace(['(', ')', ' ', "\t"], ['(', ')', '', ''], $c);
                if (array_key_exists($nc, $normalized) && trim((string)$normalized[$nc]) !== '') return $normalized[$nc];
            }
            foreach ($candidates as $c) {
                $nc = str_replace(['(', ')', ' ', "\t"], ['(', ')', '', ''], $c);
                foreach ($normalized as $k => $v) {
                    if (strpos($k, $nc) !== false && trim((string)$v) !== '') return $v;
                }
            }
            return '';
        };

        $imported = 0; $skipped = 0; $refundMatched = 0; $refundUnmatched = 0;
        $insertErrors = [];  // 保留前几条 DB 写入错误供前端展示
        foreach ($rows as $r) {
            $businessNo = trim($findField($r, ['业务流水号', '支付宝交易号', '交易号']));
            $fundFlowNo = trim($findField($r, ['账务流水号', '流水号']));
            $tradeNo    = $businessNo ?: $fundFlowNo;
            if (!$tradeNo) { $skipped++; continue; }

            // 去重:fund_flow_no 唯一 key;若该列空则用 trade_no
            $dedupKey = $fundFlowNo ?: $tradeNo;
            $exists = DB::fetchColumn(
                'SELECT id FROM purchase_flows WHERE (fund_flow_no = ?) OR (fund_flow_no IS NULL AND trade_no = ?) LIMIT 1',
                [$dedupKey, $tradeNo]
            );
            if ($exists) { $skipped++; continue; }

            $outTradeNo = trim($findField($r, ['商户订单号', '商家订单号', '业务订单号', '商户业务号']));
            $billTime   = trim($findField($r, ['完成时间', '创建时间', '交易创建时间', '付款时间', '发生时间', '账务时间']));

            $direction = 0;  // 0=未知, 1=收入, -1=支出
            $amount = 0.0;

            $directionRaw = trim($findField($r, ['收/支', '收支', '收支类型', '资金流向', '方向']));
            if ($directionRaw !== '') {
                if (preg_match('/收|入账|入|转入|入款/u', $directionRaw)) {
                    $direction = 1;
                } elseif (preg_match('/支|出账|出|转出|付款|消费|扣款|支出/u', $directionRaw)) {
                    $direction = -1;
                }
            }

            $incomeRaw  = $findField($r, ['收入金额(+元)', '收入金额(元)', '收入金额', '收入(元)', '收入']);
            $expenseRaw = $findField($r, ['支出金额(-元)', '支出金额(元)', '支出金额', '支出(元)', '支出']);
            $income  = abs((float)$incomeRaw);
            $expense = abs((float)$expenseRaw);

            if ($direction === 0) {
                if ($income > 0 && $expense == 0)      $direction = 1;
                elseif ($expense > 0 && $income == 0)  $direction = -1;
                elseif ($income > 0 && $expense > 0)   $direction = $income >= $expense ? 1 : -1;
            }

            $amountRaw = '';
            foreach (['订单金额(元)', '订单金额', '商家实收(元)', '商家实收', '发生金额(元)', '发生金额', '变动金额(元)', '变动金额', '本笔金额(元)', '本笔金额', '金额(元)', '金额'] as $cand) {
                $v = $findField($r, [$cand]);
                if ($v !== '' && (float)$v != 0) { $amountRaw = $v; break; }
            }
            $generalAmount = (float)$amountRaw;
            if ($income > 0)         $amount = $income;
            elseif ($expense > 0)    $amount = $expense;
            elseif ($generalAmount != 0) {
                $amount = abs($generalAmount);
                if ($direction === 0) $direction = $generalAmount >= 0 ? 1 : -1;
            }
            if ($direction === 0) $direction = 1;

            $buyerAcct  = trim($findField($r, ['对方账户', '交易对方', '对方支付宝账号', '对方账号']));
            $buyerName  = trim($findField($r, ['对方账户名称', '交易对方名称', '买家姓名', '对方姓名', '商家名称']));
            $subject    = trim($findField($r, ['商品名称', '业务类型', '商品说明', '业务名称', '交易类型', '备注']));
            $bizType    = trim($findField($r, ['业务类型']));
            $remarkRaw  = trim($findField($r, ['备注']));

            $isRefund = 0;
            if (mb_stripos($bizType, '退款') !== false || mb_stripos($remarkRaw, '退款') !== false) {
                $isRefund = 1;
            }

            $dirEnum = $direction === 1 ? 'income' : 'expense';
            $signedAmount = $direction === 1 ? $amount : -$amount;

            try {
                DB::insert('purchase_flows', [
                    'trade_no'      => $tradeNo,
                    'fund_flow_no'  => $fundFlowNo ?: null,
                    'out_trade_no'  => $outTradeNo ?: null,
                    'direction'     => $dirEnum,
                    'amount'        => $amount,
                    'signed_amount' => $signedAmount,
                    'is_refund'     => $isRefund,
                    'counterparty'  => $buyerName ?: null,
                    'buyer_account' => $buyerAcct ?: null,
                    'subject'       => $subject ?: null,
                    'trade_status'  => 'TRADE_SUCCESS',
                    'trade_time'    => $billTime ?: date('Y-m-d H:i:s'),
                    'source'        => 'alipay_api',
                    'remark'        => $remarkRaw ?: null,
                    'raw_data'      => json_encode($r, JSON_UNESCAPED_UNICODE),
                ]);
                $imported++;

                // 退款自动关联:本条是退款(direction=1, is_refund=1)→ 找原支出累加 refund_amount
                if ($isRefund && $direction === 1 && $businessNo) {
                    $orig = DB::fetch(
                        "SELECT id, amount, refund_amount FROM purchase_flows
                         WHERE trade_no = ? AND direction = 'expense' AND trade_no != fund_flow_no
                         LIMIT 1",
                        [$businessNo]
                    );
                    // 如果上面没找到,放宽条件再找一次(直接按业务流水号)
                    if (!$orig) {
                        $orig = DB::fetch(
                            "SELECT id, amount, refund_amount FROM purchase_flows
                             WHERE trade_no = ? AND direction = 'expense' LIMIT 1",
                            [$businessNo]
                        );
                    }
                    if ($orig) {
                        $newTotal = (float)$orig['refund_amount'] + $amount;
                        if ($newTotal <= (float)$orig['amount'] + 0.01) {
                            DB::run('UPDATE purchase_flows SET refund_amount = ?, refund_at = ? WHERE id = ?',
                                [$newTotal, $billTime ?: date('Y-m-d H:i:s'), (int)$orig['id']]);
                            $refundMatched++;
                        } else {
                            $refundUnmatched++;
                        }
                    } else {
                        $refundUnmatched++;
                    }
                }
            } catch (\Throwable $e) {
                $skipped++;
                if (count($insertErrors) < 5) {
                    $insertErrors[] = "trade_no={$tradeNo}: " . $e->getMessage();
                }
                @error_log('[alipay insert fail] ' . $tradeNo . ': ' . $e->getMessage());
            }
        }
        return [
            'imported' => $imported,
            'skipped'  => $skipped,
            'total'    => count($rows),
            'refund_matched'   => $refundMatched,
            'refund_unmatched' => $refundUnmatched,
            'insert_errors'    => $insertErrors,
            'csv_headers'      => !empty($rows) ? array_keys($rows[0]) : [],
            'sample_row'       => !empty($rows) ? $rows[0] : null,
        ];
    }

    /**
     * v2.1.27: 当日账单联调诊断 — 用多种字段组合分别发请求，看哪种能通
     * 用于排查 "enterpriseId为空" 等网关错误（区分 2.0 enterprise_id / 1.0 account_id）
     */
    public function debugTodayBills(string $idValue): array
    {
        $today     = date('Y-m-d');
        $startDate = $today . ' 00:00:00';
        $endDate   = date('Y-m-d H:i:s');
        $base = [
            'biz_scene'  => 'ISV_DEFAULT',
            'page_num'   => '1',
            'page_size'  => '20',
            'start_date' => $startDate,
            'end_date'   => $endDate,
        ];

        // 多个候选方案：不同的企业ID字段名/组合
        $attempts = [
            'A: enterprise_id'          => ['enterprise_id' => $idValue],
            'B: account_id'             => ['account_id'    => $idValue],
            'C: enterprise_id+account'  => ['enterprise_id' => $idValue, 'account_id' => $idValue],
        ];

        $results = [];
        foreach ($attempts as $label => $idFields) {
            $bizContent = json_encode(array_merge($idFields, $base), JSON_UNESCAPED_UNICODE);
            $params = $this->buildCommonParams('alipay.commerce.ec.jointaccountbill.detail.batchquery');
            $params['biz_content'] = $bizContent;
            $params['sign'] = $this->sign($params);
            try {
                $resp = $this->httpPost($this->gatewayUrl, $params);
            } catch (\Throwable $e) {
                $resp = '【请求异常】' . $e->getMessage();
            }
            // 精简响应：只取关键字段
            $short = $resp;
            $d = json_decode($resp, true);
            if (is_array($d)) {
                $node = 'alipay_commerce_ec_jointaccountbill_detail_batchquery_response';
                $body = $d[$node] ?? $d['error_response'] ?? $d;
                $short = json_encode([
                    'code'     => $body['code'] ?? '',
                    'sub_code' => $body['sub_code'] ?? '',
                    'sub_msg'  => $body['sub_msg'] ?? '',
                    'msg'      => $body['msg'] ?? '',
                    'has_bill' => isset($body['bill_list']),
                ], JSON_UNESCAPED_UNICODE);
            }
            $results[$label] = ['biz_content' => $bizContent, 'response' => $short];
        }

        return [
            'gateway'   => $this->gatewayUrl,
            'app_id'    => $this->appId,
            'sign_type' => $this->signType,
            'attempts'  => $results,
        ];
    }

    /**
     * v2.1.27: 拉取当日交易账单（企业码 EC 产品）
     * 接口：alipay.commerce.ec.jointaccountbill.detail.batchquery（交易账单批量查询）
     * 文档：https://opendocs.alipay.com/apis/03wahu
     * 特点：实时查询，无 T+1 限制；page_size 最大 20，按 has_next_page 翻页。
     *
     * @param string $enterpriseId 企业码企业ID（在后台「支付宝商家配置」中填入）
     */
    public function syncTodayBills(string $enterpriseId): array
    {
        if ($enterpriseId === '') {
            throw new \RuntimeException('未配置企业ID（enterprise_id）。请先在「支付宝商家配置」中填入企业码企业ID');
        }
        $today     = date('Y-m-d');
        $startDate = $today . ' 00:00:00';
        $endDate   = date('Y-m-d H:i:s');   // 截止到当前时间
        $pageNum   = 1;
        $pageSize  = 20;                      // 接口上限 20 条/页
        $allBills  = [];
        $imported  = 0; $skipped = 0; $insertErrors = [];

        while (true) {
            $bizContent = json_encode([
                'enterprise_id' => $enterpriseId,
                'biz_scene'     => 'ISV_DEFAULT',
                'page_num'      => (string)$pageNum,
                'page_size'     => (string)$pageSize,
                'start_date'    => $startDate,
                'end_date'      => $endDate,
            ], JSON_UNESCAPED_UNICODE);

            $params = $this->buildCommonParams('alipay.commerce.ec.jointaccountbill.detail.batchquery');
            $params['biz_content'] = $bizContent;
            $params['sign'] = $this->sign($params);

            $resp = $this->httpPost($this->gatewayUrl, $params);
            $data = json_decode($resp, true);
            if (!is_array($data)) {
                throw new \RuntimeException('当日账单接口返回非 JSON: ' . substr($resp, 0, 300));
            }

            $node = 'alipay_commerce_ec_jointaccountbill_detail_batchquery_response';
            if (!isset($data[$node])) {
                if (isset($data['error_response'])) {
                    $err = $data['error_response'];
                    throw new \RuntimeException($this->translateAlipayError(
                        (string)($err['code'] ?? ''),
                        (string)($err['msg'] ?? ''),
                        (string)($err['sub_code'] ?? ''),
                        (string)($err['sub_msg'] ?? '')
                    ));
                }
                throw new \RuntimeException('当日账单接口返回结构异常: ' . substr($resp, 0, 300));
            }
            $body = $data[$node];
            if (($body['code'] ?? '') !== '10000') {
                throw new \RuntimeException($this->translateAlipayError(
                    (string)($body['code'] ?? ''),
                    (string)($body['msg'] ?? ''),
                    (string)($body['sub_code'] ?? ''),
                    (string)($body['sub_msg'] ?? '')
                ));
            }

            $billList = $body['bill_list'] ?? [];
            if (empty($billList)) break;

            foreach ($billList as $bill) {
                // 字段对照文档 03wahu：bill_no=账单业务号(唯一) / biz_no=订单号
                //   amount=消费金额(元) / title=账单标题 / in_out: 1=退款 2=支付 / biz_date=业务时间
                $billNo = trim($bill['bill_no'] ?? '');
                $bizNo  = trim($bill['biz_no']  ?? '');
                $dedup  = $billNo ?: $bizNo;
                if (!$dedup) { $skipped++; continue; }

                // 去重：fund_flow_no 唯一；为空则用 trade_no
                $exists = DB::fetchColumn(
                    'SELECT id FROM purchase_flows WHERE (fund_flow_no = ?) OR (fund_flow_no IS NULL AND trade_no = ?) LIMIT 1',
                    [$dedup, $bizNo]
                );
                if ($exists) { $skipped++; continue; }

                // in_out: 2=支付（企业代付出去 → expense），1=退款（钱退回 → income）
                $inOut     = (string)($bill['in_out'] ?? '2');
                $isRefund  = ($inOut === '1') ? 1 : 0;
                $direction = ($inOut === '1') ? 'income' : 'expense';
                $amount    = (float)str_replace(',', '', trim((string)($bill['amount'] ?? '0')));
                // biz_date 可能是 "yyyy-MM-dd HH:mm:ss" 或毫秒时间戳(如 1780373157000)
                $rawDate   = trim((string)($bill['biz_date'] ?? ''));
                if ($rawDate !== '' && ctype_digit($rawDate)) {
                    // 纯数字 → 毫秒时间戳，除以 1000 转秒
                    $ts = (int)($rawDate / 1000);
                    $tradeTime = date('Y-m-d H:i:s', $ts);
                } elseif ($rawDate !== '') {
                    $tradeTime = $rawDate;
                } else {
                    $tradeTime = date('Y-m-d H:i:s');
                }
                $subject   = trim($bill['title'] ?? '');

                try {
                    DB::insert('purchase_flows', [
                        'trade_no'     => $bizNo ?: $dedup,
                        'fund_flow_no' => $billNo ?: null,
                        'out_trade_no' => '',
                        'amount'       => $amount,
                        'direction'    => $direction,
                        'trade_status' => 'TRADE_SUCCESS',
                        'trade_time'   => $tradeTime,
                        'subject'      => $subject,
                        'is_refund'    => $isRefund,
                        'matched'      => 0,
                    ]);
                    $imported++;
                    $allBills[] = $bill;
                } catch (\Throwable $e) {
                    if (count($insertErrors) < 10) {
                        $insertErrors[] = "bill_no={$billNo}: " . $e->getMessage();
                    }
                }
            }

            // 翻页：has_next_page 为 true 且本页满 20 条才继续
            $hasNext = !empty($body['has_next_page'])
                       && ($body['has_next_page'] === true || $body['has_next_page'] === 'true');
            if (!$hasNext || count($billList) < $pageSize) break;
            $pageNum++;
        }

        // 跨日重新匹配未匹配的退款
        try { AlipayClient::rematchRefunds(); } catch (\Throwable $e) {}

        return [
            'imported'      => $imported,
            'skipped'       => $skipped,
            'total'         => count($allBills) + $skipped,
            'refund_matched'=> 0,
            'insert_errors' => $insertErrors,
        ];
    }

    /** 重新匹配未关联的退款行(用于历史数据补匹配) */
    public static function rematchRefunds(): array
    {
        $unmatched = DB::fetchAll(
            "SELECT trade_no, amount, trade_time, subject FROM purchase_flows
             WHERE is_refund = 1 AND direction = 'income'
             ORDER BY id ASC"
        );
        $matched = 0; $skipped = 0;
        foreach ($unmatched as $rf) {
            $orig = DB::fetch(
                "SELECT id, amount, refund_amount FROM purchase_flows
                 WHERE trade_no = ? AND direction = 'expense' AND is_refund = 0 LIMIT 1",
                [$rf['trade_no']]
            );
            if (!$orig) { $skipped++; continue; }
            $newTotal = (float)$orig['refund_amount'] + (float)$rf['amount'];
            if ($newTotal > (float)$orig['amount'] + 0.01) { $skipped++; continue; }
            DB::run('UPDATE purchase_flows SET refund_amount = ?, refund_at = ? WHERE id = ?',
                [$newTotal, $rf['trade_time'], (int)$orig['id']]);
            $matched++;
        }
        return ['matched' => $matched, 'unmatched' => $skipped];
    }

    // ───────── 内部 ─────────

    private function buildCommonParams(string $method): array
    {
        return [
            'app_id'    => $this->appId,
            'method'    => $method,
            'format'    => $this->format,
            'charset'   => $this->charset,
            'sign_type' => $this->signType,
            'timestamp' => date('Y-m-d H:i:s'),
            'version'   => $this->version,
        ];
    }

    /** RSA2 签名 — 跳过空值,这是关键点 */
    private function sign(array $params): string
    {
        ksort($params);
        $parts = [];
        foreach ($params as $k => $v) {
            if ($v === '' || $v === null) continue;
            if ($k === 'sign') continue;
            $parts[] = $k . '=' . $v;
        }
        $strToSign = implode('&', $parts);

        $algo = ($this->signType === 'RSA') ? OPENSSL_ALGO_SHA1 : OPENSSL_ALGO_SHA256;
        $sign = '';
        $ok = openssl_sign($strToSign, $sign, $this->merchantPrivateKey, $algo);
        if (!$ok) {
            throw new \RuntimeException('openssl_sign 失败: ' . openssl_error_string());
        }
        return base64_encode($sign);
    }

    /** 验证响应签名 — 必须从原始 JSON 文本提取节点(不能 unescape) */
    private function verifyResponse(string $resp, string $sign, string $node): bool
    {
        $needle = '"' . $node . '"';
        $pos = strpos($resp, $needle);
        if ($pos === false) return false;
        $start = strpos($resp, '{', $pos + strlen($needle));
        if ($start === false) return false;

        $depth = 0; $end = -1;
        $inStr = false;
        $len = strlen($resp);
        for ($i = $start; $i < $len; $i++) {
            $c = $resp[$i];
            if ($inStr) {
                if ($c === '\\') { $i++; continue; }
                if ($c === '"') $inStr = false;
                continue;
            }
            if ($c === '"') { $inStr = true; continue; }
            if ($c === '{') $depth++;
            elseif ($c === '}') {
                $depth--;
                if ($depth === 0) { $end = $i; break; }
            }
        }
        if ($end < 0) return false;

        $strToVerify = substr($resp, $start, $end - $start + 1);
        $algo = ($this->signType === 'RSA') ? OPENSSL_ALGO_SHA1 : OPENSSL_ALGO_SHA256;
        $result = openssl_verify($strToVerify, base64_decode($sign), $this->alipayPublicKey, $algo);
        return $result === 1;
    }

    private function httpPost(string $url, array $params): string
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded;charset=' . $this->charset],
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($err) throw new \RuntimeException("curl: $err");
        if ($code !== 200) throw new \RuntimeException("HTTP $code: " . substr($resp, 0, 200));
        return $resp;
    }

    /** 读取支付宝账单 CSV(GBK 编码,有总计行需跳过) */
    private function readCsv(string $path): array
    {
        $rows = [];
        $content = file_get_contents($path);
        if (function_exists('mb_convert_encoding')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'GBK,UTF-8');
        }
        $lines = preg_split('/\r?\n/', $content);
        $header = null;
        foreach ($lines as $line) {
            $line = trim($line);
            if (!$line) continue;
            if ($line[0] === '#') continue;
            $cells = str_getcsv($line);
            if (count($cells) < 5) continue;
            $cells = array_map(function($c){ return trim($c, " \t\r\n"); }, $cells);
            if ($header === null) {
                $header = $cells;
                continue;
            }
            if (count($cells) !== count($header)) continue;
            $rows[] = array_combine($header, $cells);
        }
        return $rows;
    }

    /** 智能识别 PKCS#1 vs PKCS#8 通过 DER 中的 OID */
    private function normalizePrivateKey(string $key): string
    {
        $key = trim($key);
        if (strpos($key, 'BEGIN') !== false) return $key;

        $clean = preg_replace('/\s+/', '', $key);
        $der = base64_decode($clean, true);
        $isPkcs8 = false;
        if ($der !== false && strlen($der) > 30) {
            // PKCS#8 OID 1.2.840.113549.1.1.1 → DER bytes
            $oidBytes = "\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x01\x01";
            if (strpos($der, $oidBytes) !== false) $isPkcs8 = true;
        }
        $header = $isPkcs8 ? 'PRIVATE KEY' : 'RSA PRIVATE KEY';
        $pem = "-----BEGIN $header-----\n" . wordwrap($clean, 64, "\n", true) . "\n-----END $header-----";

        if (@openssl_pkey_get_private($pem) === false) {
            $altHeader = $isPkcs8 ? 'RSA PRIVATE KEY' : 'PRIVATE KEY';
            $alt = "-----BEGIN $altHeader-----\n" . wordwrap($clean, 64, "\n", true) . "\n-----END $altHeader-----";
            if (@openssl_pkey_get_private($alt) !== false) return $alt;
        }
        return $pem;
    }

    private function normalizePublicKey(string $key): string
    {
        $key = trim($key);
        if (strpos($key, 'BEGIN') !== false) return $key;
        $clean = preg_replace('/\s+/', '', $key);
        return "-----BEGIN PUBLIC KEY-----\n" . wordwrap($clean, 64, "\n", true) . "\n-----END PUBLIC KEY-----";
    }
}