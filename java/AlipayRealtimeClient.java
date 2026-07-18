/*
 * 支付宝实时账单流水拉取 —— Java 参考实现（框架无关）
 *
 * 接口: alipay.commerce.ec.jointaccountbill.detail.batchquery（企业码 EC 交易账单批量查询）
 * 特点: 实时查询当天截至当前时刻的账单，无 T+1 限制；page_size 上限 20，按 has_next_page 翻页。
 * 文档: https://opendocs.alipay.com/apis/03wahu
 *
 * 依赖: org.json（解析响应 JSON）。Maven:
 *   <dependency><groupId>org.json</groupId><artifactId>json</artifactId><version>20240303</version></dependency>
 * 也可替换为 Jackson / Gson / Fastjson。签名与请求仅用 JDK 标准库。
 *
 * 可直接接入 Spring Boot / Micronaut / 任意框架；本类不含入库逻辑，只返回结构化账单。
 */
package com.example.alipay;

import org.json.JSONArray;
import org.json.JSONObject;

import javax.net.ssl.HttpsURLConnection;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.security.KeyFactory;
import java.security.PrivateKey;
import java.security.Signature;
import java.security.spec.PKCS8EncodedKeySpec;
import java.text.SimpleDateFormat;
import java.util.ArrayList;
import java.util.Base64;
import java.util.Date;
import java.util.List;
import java.util.Map;
import java.util.TreeMap;

public class AlipayRealtimeClient {

    private static final String GATEWAY   = "https://openapi.alipay.com/gateway.do";
    private static final String METHOD    = "alipay.commerce.ec.jointaccountbill.detail.batchquery";
    private static final String RESP_NODE = "alipay_commerce_ec_jointaccountbill_detail_batchquery_response";

    private final String appId;
    private final String signType;   // RSA2 / RSA
    private final String gatewayUrl;
    private final PrivateKey privateKey;

    public AlipayRealtimeClient(String appId, String merchantPrivateKey) throws Exception {
        this(appId, merchantPrivateKey, "RSA2", GATEWAY);
    }

    public AlipayRealtimeClient(String appId, String merchantPrivateKey,
                                String signType, String gatewayUrl) throws Exception {
        if (appId == null || appId.isEmpty() || merchantPrivateKey == null || merchantPrivateKey.isEmpty()) {
            throw new IllegalArgumentException("appId 与应用私钥必填");
        }
        this.appId = appId;
        this.signType = signType;
        this.gatewayUrl = gatewayUrl;
        this.privateKey = loadPkcs8PrivateKey(merchantPrivateKey);
    }

    // ---------- 账单条目统一结构 ----------
    public static class Bill {
        public String tradeNo;      // biz_no
        public String fundFlowNo;   // bill_no（唯一，去重键）
        public double amount;
        public String direction;    // income / expense
        public int isRefund;        // 1=退款 0=支付
        public String subject;      // title
        public String tradeTime;    // yyyy-MM-dd HH:mm:ss
        public JSONObject raw;
    }

    /** 拉取当天（00:00:00 ~ 当前时刻）全部账单，自动翻页。 */
    public List<Bill> fetchTodayBills(String enterpriseId) throws Exception {
        if (enterpriseId == null || enterpriseId.isEmpty()) {
            throw new IllegalArgumentException("未配置企业ID（enterprise_id）");
        }
        SimpleDateFormat dt = new SimpleDateFormat("yyyy-MM-dd HH:mm:ss");
        SimpleDateFormat day = new SimpleDateFormat("yyyy-MM-dd");
        Date now = new Date();
        String startDate = day.format(now) + " 00:00:00";
        String endDate = dt.format(now);

        int pageNum = 1;
        final int pageSize = 20;
        List<Bill> bills = new ArrayList<>();

        while (true) {
            JSONObject bizContent = new JSONObject();
            bizContent.put("enterprise_id", enterpriseId);
            bizContent.put("biz_scene", "ISV_DEFAULT");
            bizContent.put("page_num", String.valueOf(pageNum));
            bizContent.put("page_size", String.valueOf(pageSize));
            bizContent.put("start_date", startDate);
            bizContent.put("end_date", endDate);

            TreeMap<String, String> params = commonParams();
            params.put("biz_content", bizContent.toString());
            params.put("sign", sign(params));

            String raw = post(params);
            JSONObject data = new JSONObject(raw);
            if (data.has("error_response") && !data.has(RESP_NODE)) {
                throw new RuntimeException(fmtErr(data.getJSONObject("error_response")));
            }
            JSONObject body = data.optJSONObject(RESP_NODE);
            if (body == null || !"10000".equals(body.optString("code"))) {
                throw new RuntimeException(fmtErr(body == null ? new JSONObject() : body));
            }

            JSONArray list = body.optJSONArray("bill_list");
            if (list == null || list.isEmpty()) break;
            for (int i = 0; i < list.length(); i++) {
                bills.add(normalizeBill(list.getJSONObject(i)));
            }

            boolean hasNext = "true".equalsIgnoreCase(body.optString("has_next_page"));
            if (!hasNext || list.length() < pageSize) break;
            pageNum++;
        }
        return bills;
    }

    // ---------- 内部 ----------
    private TreeMap<String, String> commonParams() {
        TreeMap<String, String> p = new TreeMap<>();
        p.put("app_id", appId);
        p.put("method", METHOD);
        p.put("format", "JSON");
        p.put("charset", "utf-8");
        p.put("sign_type", signType);
        p.put("timestamp", new SimpleDateFormat("yyyy-MM-dd HH:mm:ss").format(new Date()));
        p.put("version", "1.0");
        return p;
    }

    /** 关键：剔除空值与 sign，key 升序（TreeMap 天然有序），k=v& 拼接（value 不 URL 编码）。 */
    private String sign(Map<String, String> params) throws Exception {
        StringBuilder sb = new StringBuilder();
        for (Map.Entry<String, String> e : params.entrySet()) {
            String k = e.getKey(), v = e.getValue();
            if ("sign".equals(k) || v == null || v.isEmpty()) continue;
            if (sb.length() > 0) sb.append('&');
            sb.append(k).append('=').append(v);
        }
        String algo = "RSA".equals(signType) ? "SHA1withRSA" : "SHA256withRSA";
        Signature signature = Signature.getInstance(algo);
        signature.initSign(privateKey);
        signature.update(sb.toString().getBytes(StandardCharsets.UTF_8));
        return Base64.getEncoder().encodeToString(signature.sign());
    }

    private String post(Map<String, String> params) throws Exception {
        StringBuilder form = new StringBuilder();
        for (Map.Entry<String, String> e : params.entrySet()) {
            if (form.length() > 0) form.append('&');
            form.append(java.net.URLEncoder.encode(e.getKey(), "UTF-8"))
                .append('=')
                .append(java.net.URLEncoder.encode(e.getValue(), "UTF-8"));
        }
        URL url = new URL(gatewayUrl);
        HttpURLConnection conn = (HttpURLConnection) url.openConnection();
        conn.setRequestMethod("POST");
        conn.setDoOutput(true);
        conn.setConnectTimeout(30000);
        conn.setReadTimeout(30000);
        conn.setRequestProperty("Content-Type", "application/x-www-form-urlencoded;charset=utf-8");
        try (OutputStream os = conn.getOutputStream()) {
            os.write(form.toString().getBytes(StandardCharsets.UTF_8));
        }
        int code = conn.getResponseCode();
        java.io.InputStream in = code == 200 ? conn.getInputStream() : conn.getErrorStream();
        java.io.ByteArrayOutputStream buf = new java.io.ByteArrayOutputStream();
        byte[] tmp = new byte[4096];
        int n;
        while ((n = in.read(tmp)) != -1) buf.write(tmp, 0, n);
        String resp = buf.toString("UTF-8");
        if (code != 200) throw new RuntimeException("HTTP " + code + ": " + resp);
        return resp;
    }

    private static Bill normalizeBill(JSONObject b) {
        Bill bill = new Bill();
        String inOut = b.optString("in_out", "2");       // 1=退款 2=支付
        String bizNo = b.optString("biz_no", "").trim();
        String billNo = b.optString("bill_no", "").trim();
        bill.tradeNo = !bizNo.isEmpty() ? bizNo : billNo;
        bill.fundFlowNo = billNo.isEmpty() ? null : billNo;
        bill.amount = Double.parseDouble(b.optString("amount", "0").replace(",", "").trim());
        bill.direction = "1".equals(inOut) ? "income" : "expense";
        bill.isRefund = "1".equals(inOut) ? 1 : 0;
        bill.subject = b.optString("title", "").trim();

        String rawDate = b.optString("biz_date", "").trim();
        SimpleDateFormat dt = new SimpleDateFormat("yyyy-MM-dd HH:mm:ss");
        if (!rawDate.isEmpty() && rawDate.matches("\\d+")) {
            bill.tradeTime = dt.format(new Date(Long.parseLong(rawDate))); // 毫秒时间戳
        } else if (!rawDate.isEmpty()) {
            bill.tradeTime = rawDate;
        } else {
            bill.tradeTime = dt.format(new Date());
        }
        bill.raw = b;
        return bill;
    }

    private static String fmtErr(JSONObject err) {
        String sub = err.optString("sub_code", "");
        String subMsg = err.optString("sub_msg", "");
        return "支付宝接口错误 [" + err.optString("code", "")
                + (sub.isEmpty() ? "" : "/" + sub) + "] " + err.optString("msg", "")
                + (subMsg.isEmpty() ? "" : " - " + subMsg);
    }

    /** 支持完整 PEM 或纯 base64（PKCS#8）。PKCS#1 请先转 PKCS#8。 */
    private static PrivateKey loadPkcs8PrivateKey(String key) throws Exception {
        String clean = key.replaceAll("-----[A-Z ]+-----", "").replaceAll("\\s+", "");
        byte[] der = Base64.getDecoder().decode(clean);
        PKCS8EncodedKeySpec spec = new PKCS8EncodedKeySpec(der);
        return KeyFactory.getInstance("RSA").generatePrivate(spec);
    }

    // 示例
    public static void main(String[] args) throws Exception {
        AlipayRealtimeClient client = new AlipayRealtimeClient(
                "YOUR_APP_ID", "YOUR_APP_PRIVATE_KEY");
        for (Bill b : client.fetchTodayBills("YOUR_ENTERPRISE_ID")) {
            System.out.printf("%s %s %.2f %s%n", b.tradeTime, b.direction, b.amount, b.subject);
        }
    }
}
