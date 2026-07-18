<?php
/**
 * 支付宝配置示例
 *
 * ⚠️ 请复制为你自己的配置来源（数据库 alipay_config 表 / .env / 本文件的真实版本），
 *    并填入真实凭据。切勿把真实的 AppID / 私钥 / 企业ID 提交到 Git 仓库。
 *
 * 在生产项目中，这些值通常存储在数据库 alipay_config 表（is_active=1 的一行），
 * 由后台「支付宝商家配置」页面维护，而非硬编码在代码里。
 */
return [
    // 支付宝开放平台自研应用 AppID
    'app_id'               => 'YOUR_APP_ID',

    // 签名算法：RSA2（SHA256，推荐）或 RSA（SHA1）
    'sign_type'            => 'RSA2',

    // 应用私钥（PKCS#1 或 PKCS#8 均可，可带或不带 PEM 头尾）
    // 兼容旧字段名：private_key
    'merchant_private_key' => 'YOUR_APP_PRIVATE_KEY',

    // 支付宝公钥（以 MII 开头的 base64）
    'alipay_public_key'    => 'ALIPAY_PUBLIC_KEY',

    // 网关地址（生产）
    'gateway_url'          => 'https://openapi.alipay.com/gateway.do',

    // 企业码企业ID —— 拉取「当日实时账单」必填，形如 2088xxxxxxxxxxxx
    // 需应用已开通「企业码/因公付」产品并完成企业入驻签约
    'enterprise_id'        => 'YOUR_ENTERPRISE_ID',
];
