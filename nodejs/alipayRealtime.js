/**
 * 支付宝实时账单流水拉取 —— Node.js 参考实现（框架无关）
 *
 * 接口: alipay.commerce.ec.jointaccountbill.detail.batchquery（企业码 EC 交易账单批量查询）
 * 特点: 实时查询当天截至当前时刻的账单，无 T+1 限制；page_size 上限 20，按 has_next_page 翻页。
 * 文档: https://opendocs.alipay.com/apis/03wahu
 *
 * 仅依赖 Node 内置模块（crypto / https / querystring），无第三方依赖。
 * 可直接接入 Express / Koa / Nest / Egg 等任意框架；本文件不含入库逻辑，只返回结构化账单。
 */
'use strict';

const crypto = require('crypto');
const https = require('https');
const { URL } = require('url');
const querystring = require('querystring');

const GATEWAY = 'https://openapi.alipay.com/gateway.do';
const METHOD = 'alipay.commerce.ec.jointaccountbill.detail.batchquery';
const RESP_NODE = 'alipay_commerce_ec_jointaccountbill_detail_batchquery_response';

function pad2(n) { return String(n).padStart(2, '0'); }
function fmtDateTime(d) {
  return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())} ` +
         `${pad2(d.getHours())}:${pad2(d.getMinutes())}:${pad2(d.getSeconds())}`;
}

function normalizePrivateKey(key) {
  key = String(key).trim();
  if (key.includes('BEGIN')) return key;
  const clean = key.replace(/\s+/g, '');
  const wrapped = clean.replace(/(.{64})/g, '$1\n');
  // 支付宝应用私钥多为 PKCS#8；crypto 会按头部识别
  return `-----BEGIN PRIVATE KEY-----\n${wrapped}\n-----END PRIVATE KEY-----\n`;
}

function normalizePublicKey(key) {
  key = String(key).trim();
  if (key.includes('BEGIN')) return key;
  const clean = key.replace(/\s+/g, '');
  const wrapped = clean.replace(/(.{64})/g, '$1\n');
  return `-----BEGIN PUBLIC KEY-----\n${wrapped}\n-----END PUBLIC KEY-----\n`;
}

class AlipayRealtimeClient {
  constructor({ appId, merchantPrivateKey, alipayPublicKey = null,
                gatewayUrl = GATEWAY, signType = 'RSA2' } = {}) {
    if (!appId || !merchantPrivateKey) throw new Error('appId 与应用私钥必填');
    this.appId = appId;
    this.gatewayUrl = gatewayUrl;
    this.signType = signType;
    this.privateKey = normalizePrivateKey(merchantPrivateKey);
    this.publicKey = alipayPublicKey ? normalizePublicKey(alipayPublicKey) : null;
  }

  commonParams() {
    return {
      app_id: this.appId,
      method: METHOD,
      format: 'JSON',
      charset: 'utf-8',
      sign_type: this.signType,
      timestamp: fmtDateTime(new Date()),
      version: '1.0',
    };
  }

  // 关键：剔除空值与 sign，key 升序，k=v& 拼接（value 不做 URL 编码）
  sign(params) {
    const str = Object.keys(params)
      .filter((k) => k !== 'sign' && params[k] !== '' && params[k] != null)
      .sort()
      .map((k) => `${k}=${params[k]}`)
      .join('&');
    const algo = this.signType === 'RSA' ? 'RSA-SHA1' : 'RSA-SHA256';
    return crypto.createSign(algo).update(str, 'utf8').sign(this.privateKey, 'base64');
  }

  post(params) {
    return new Promise((resolve, reject) => {
      const body = querystring.stringify(params);
      const u = new URL(this.gatewayUrl);
      const req = https.request(
        {
          hostname: u.hostname,
          path: u.pathname + u.search,
          method: 'POST',
          timeout: 30000,
          headers: {
            'Content-Type': 'application/x-www-form-urlencoded;charset=utf-8',
            'Content-Length': Buffer.byteLength(body),
          },
        },
        (res) => {
          let data = '';
          res.setEncoding('utf8');
          res.on('data', (c) => (data += c));
          res.on('end', () => resolve(data));
        }
      );
      req.on('error', reject);
      req.on('timeout', () => req.destroy(new Error('请求超时')));
      req.write(body);
      req.end();
    });
  }

  /** 拉取当天（00:00:00 ~ 当前时刻）全部账单，自动翻页。返回结构化账单数组。 */
  async fetchTodayBills(enterpriseId) {
    if (!enterpriseId) throw new Error('未配置企业ID（enterprise_id）');
    const now = new Date();
    const y = now.getFullYear(), m = pad2(now.getMonth() + 1), d = pad2(now.getDate());
    const startDate = `${y}-${m}-${d} 00:00:00`;
    const endDate = fmtDateTime(now);
    const pageSize = 20;
    let pageNum = 1;
    const bills = [];

    for (;;) {
      const params = this.commonParams();
      params.biz_content = JSON.stringify({
        enterprise_id: enterpriseId,
        biz_scene: 'ISV_DEFAULT',
        page_num: String(pageNum),
        page_size: String(pageSize),
        start_date: startDate,
        end_date: endDate,
      });
      params.sign = this.sign(params);

      const raw = await this.post(params);
      const data = JSON.parse(raw);
      if (data.error_response && !data[RESP_NODE]) throw new Error(fmtErr(data.error_response));
      const bodyNode = data[RESP_NODE] || {};
      if (String(bodyNode.code) !== '10000') throw new Error(fmtErr(bodyNode));

      const list = bodyNode.bill_list || [];
      if (list.length === 0) break;
      for (const b of list) bills.push(normalizeBill(b));

      const hasNext = String(bodyNode.has_next_page).toLowerCase() === 'true';
      if (!hasNext || list.length < pageSize) break;
      pageNum += 1;
    }
    return bills;
  }
}

/** 支付宝原始账单条目 → 统一结构，方便任意框架落库 */
function normalizeBill(bill) {
  const inOut = String(bill.in_out ?? '2'); // 1=退款 2=支付
  const rawDate = String(bill.biz_date ?? '').trim();
  let tradeTime;
  if (rawDate && /^\d+$/.test(rawDate)) {
    tradeTime = fmtDateTime(new Date(Number(rawDate))); // 毫秒时间戳
  } else if (rawDate) {
    tradeTime = rawDate;
  } else {
    tradeTime = fmtDateTime(new Date());
  }
  return {
    tradeNo: String(bill.biz_no || bill.bill_no || '').trim(),
    fundFlowNo: String(bill.bill_no || '').trim() || null, // 唯一，去重键
    amount: parseFloat(String(bill.amount ?? '0').replace(/,/g, '')),
    direction: inOut === '1' ? 'income' : 'expense',
    isRefund: inOut === '1' ? 1 : 0,
    subject: String(bill.title || '').trim(),
    tradeTime,
    raw: bill,
  };
}

function fmtErr(err) {
  const sub = err.sub_code ? `/${err.sub_code}` : '';
  const subMsg = err.sub_msg ? ` - ${err.sub_msg}` : '';
  return `支付宝接口错误 [${err.code || ''}${sub}] ${err.msg || ''}${subMsg}`;
}

module.exports = { AlipayRealtimeClient, normalizeBill };

// 示例（node alipayRealtime.js）
if (require.main === module) {
  const client = new AlipayRealtimeClient({
    appId: 'YOUR_APP_ID',
    merchantPrivateKey: 'YOUR_APP_PRIVATE_KEY',
    alipayPublicKey: 'ALIPAY_PUBLIC_KEY',
  });
  client
    .fetchTodayBills('YOUR_ENTERPRISE_ID')
    .then((rows) => console.log(rows))
    .catch((e) => console.error(e.message));
}
