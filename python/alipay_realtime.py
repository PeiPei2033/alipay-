"""
支付宝实时账单流水拉取 —— Python 参考实现（框架无关）

接口: alipay.commerce.ec.jointaccountbill.detail.batchquery（企业码 EC 交易账单批量查询）
特点: 实时查询当天截至当前时刻的账单，无 T+1 限制；page_size 上限 20，按 has_next_page 翻页。
文档: https://opendocs.alipay.com/apis/03wahu

依赖: cryptography  (pip install cryptography)
      仅用标准库 urllib 发请求，可自行替换为 requests / httpx / aiohttp 等。

本实现只负责“调接口 + 验签 + 返回结构化账单”，不含任何入库逻辑，
可直接接入 Django / Flask / FastAPI 等任意框架的 ORM。
"""
from __future__ import annotations

import base64
import json
import time
import urllib.parse
import urllib.request
from datetime import datetime
from typing import Any

from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import padding

GATEWAY = "https://openapi.alipay.com/gateway.do"
METHOD = "alipay.commerce.ec.jointaccountbill.detail.batchquery"
RESP_NODE = "alipay_commerce_ec_jointaccountbill_detail_batchquery_response"


def _normalize_private_key(key: str):
    """接受完整 PEM，或纯 base64（自动补 PKCS#8/PKCS#1 头尾）。"""
    key = key.strip()
    if "BEGIN" not in key:
        clean = "".join(key.split())
        wrapped = "\n".join(clean[i : i + 64] for i in range(0, len(clean), 64))
        for header in ("PRIVATE KEY", "RSA PRIVATE KEY"):
            pem = f"-----BEGIN {header}-----\n{wrapped}\n-----END {header}-----\n"
            try:
                return serialization.load_pem_private_key(pem.encode(), password=None)
            except Exception:
                continue
        raise ValueError("应用私钥格式无效：无法作为 PKCS#8 或 PKCS#1 加载")
    return serialization.load_pem_private_key(key.encode(), password=None)


def _normalize_public_key(key: str):
    key = key.strip()
    if "BEGIN" not in key:
        clean = "".join(key.split())
        wrapped = "\n".join(clean[i : i + 64] for i in range(0, len(clean), 64))
        key = f"-----BEGIN PUBLIC KEY-----\n{wrapped}\n-----END PUBLIC KEY-----\n"
    return serialization.load_pem_public_key(key.encode())


class AlipayRealtimeClient:
    def __init__(
        self,
        app_id: str,
        merchant_private_key: str,
        alipay_public_key: str | None = None,
        gateway_url: str = GATEWAY,
        sign_type: str = "RSA2",
    ):
        if not app_id or not merchant_private_key:
            raise ValueError("app_id 与应用私钥必填")
        self.app_id = app_id
        self.gateway_url = gateway_url
        self.sign_type = sign_type
        self._private_key = _normalize_private_key(merchant_private_key)
        self._public_key = _normalize_public_key(alipay_public_key) if alipay_public_key else None

    # ---------- 签名 ----------
    def _common_params(self) -> dict[str, str]:
        return {
            "app_id": self.app_id,
            "method": METHOD,
            "format": "JSON",
            "charset": "utf-8",
            "sign_type": self.sign_type,
            "timestamp": datetime.now().strftime("%Y-%m-%d %H:%M:%S"),
            "version": "1.0",
        }

    def _sign(self, params: dict[str, str]) -> str:
        # 关键：剔除空值与 sign，key 升序，k=v& 拼接（value 不做 URL 编码）
        items = sorted(
            (k, v) for k, v in params.items() if v not in ("", None) and k != "sign"
        )
        to_sign = "&".join(f"{k}={v}" for k, v in items).encode("utf-8")
        algo = hashes.SHA1() if self.sign_type == "RSA" else hashes.SHA256()
        signature = self._private_key.sign(to_sign, padding.PKCS1v15(), algo)
        return base64.b64encode(signature).decode()

    def _post(self, params: dict[str, str]) -> str:
        body = urllib.parse.urlencode(params).encode("utf-8")
        req = urllib.request.Request(
            self.gateway_url,
            data=body,
            headers={"Content-Type": "application/x-www-form-urlencoded;charset=utf-8"},
        )
        with urllib.request.urlopen(req, timeout=30) as resp:
            return resp.read().decode("utf-8")

    # ---------- 业务 ----------
    def fetch_today_bills(self, enterprise_id: str) -> list[dict[str, Any]]:
        """拉取当天（00:00:00 ~ 当前时刻）全部账单，自动翻页。返回原始账单条目列表。"""
        if not enterprise_id:
            raise ValueError("未配置企业ID（enterprise_id）")
        today = datetime.now().strftime("%Y-%m-%d")
        start_date = f"{today} 00:00:00"
        end_date = datetime.now().strftime("%Y-%m-%d %H:%M:%S")
        page_num, page_size = 1, 20
        bills: list[dict[str, Any]] = []

        while True:
            biz_content = json.dumps(
                {
                    "enterprise_id": enterprise_id,
                    "biz_scene": "ISV_DEFAULT",
                    "page_num": str(page_num),
                    "page_size": str(page_size),
                    "start_date": start_date,
                    "end_date": end_date,
                },
                ensure_ascii=False,
            )
            params = self._common_params()
            params["biz_content"] = biz_content
            params["sign"] = self._sign(params)

            raw = self._post(params)
            data = json.loads(raw)
            if "error_response" in data and RESP_NODE not in data:
                err = data["error_response"]
                raise RuntimeError(_fmt_err(err))
            body = data.get(RESP_NODE, {})
            if str(body.get("code")) != "10000":
                raise RuntimeError(_fmt_err(body))

            page = body.get("bill_list") or []
            if not page:
                break
            bills.extend(normalize_bill(b) for b in page)

            has_next = str(body.get("has_next_page")).lower() == "true"
            if not has_next or len(page) < page_size:
                break
            page_num += 1
        return bills


def normalize_bill(bill: dict[str, Any]) -> dict[str, Any]:
    """把支付宝原始账单条目转成统一结构，方便任意框架落库。"""
    in_out = str(bill.get("in_out", "2"))
    raw_date = str(bill.get("biz_date", "")).strip()
    if raw_date.isdigit():  # 毫秒时间戳
        trade_time = datetime.fromtimestamp(int(raw_date) / 1000).strftime("%Y-%m-%d %H:%M:%S")
    elif raw_date:
        trade_time = raw_date
    else:
        trade_time = datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    return {
        "trade_no": (bill.get("biz_no") or bill.get("bill_no") or "").strip(),
        "fund_flow_no": (bill.get("bill_no") or "").strip() or None,  # 唯一，去重键
        "amount": float(str(bill.get("amount", "0")).replace(",", "")),
        "direction": "income" if in_out == "1" else "expense",  # 1=退款 2=支付
        "is_refund": 1 if in_out == "1" else 0,
        "subject": (bill.get("title") or "").strip(),
        "trade_time": trade_time,
        "raw": bill,
    }


def _fmt_err(err: dict[str, Any]) -> str:
    return (
        f"支付宝接口错误 [{err.get('code','')}"
        f"{'/' + err.get('sub_code') if err.get('sub_code') else ''}] "
        f"{err.get('msg','')}"
        f"{' - ' + err.get('sub_msg') if err.get('sub_msg') else ''}"
    )


if __name__ == "__main__":
    client = AlipayRealtimeClient(
        app_id="YOUR_APP_ID",
        merchant_private_key="YOUR_APP_PRIVATE_KEY",
        alipay_public_key="ALIPAY_PUBLIC_KEY",
    )
    for row in client.fetch_today_bills("YOUR_ENTERPRISE_ID"):
        print(row)
