<?php

namespace WonderGame\EsUtility\HttpController\Api;

use WonderGame\EsUtility\Common\Classes\LamOpenssl;

trait BaseTrait
{
    protected $rsa = [];

    protected function onRequest(?string $action): ?bool
    {
        return parent::onRequest($action)
            && (($this->input['encry'] ?? '') == 'md5' ? $this->_checkMd5Sign() : $this->_checkRsaSign());
    }

    protected function _checkRsaSign()
    {
        $secret = $this->input[config('RSA.key')] ?? '';
        if ( ! is_string($secret) || $secret === '') {
            return false;
        }
        $data = LamOpenssl::getInstance()->decrypt($secret);
        $payload = is_string($data) ? json_decode($data, true) : null;
        if ( ! is_array($payload)) {
            return false;
        }
        // 公钥随客户端分发，任何人都能用公钥加密伪造报文；解密后必须再校验带 apikey 的签名
        if ( ! lan_sign_verify($payload)) {
            return false;
        }
        // 协议字段不交给业务层，业务数据里的 time 等字段保持原样
        if (isset($payload['_time'])) {
            unset($payload['encry'], $payload['_time'], $payload['nonce'], $payload['sign']);
        } else {
            // 兼容 v2.14.22 刚上线时用 time 作为协议时间戳的报文
            unset($payload['encry'], $payload['time'], $payload['nonce'], $payload['sign']);
        }
        $this->rsa = $payload;
        return true;
    }

    protected function _checkMd5Sign()
    {
        // 验签取原始参数，不用 $this->input（可能被 httpOnRequestFunc 改写过），见 request_raw_params
        // lan_sign_verify 兼容新规则（_time/time + nonce）与旧规则 md5(encry.time.apikey)
        $ok = lan_sign_verify(request_raw_params($this->request()));
        if ($ok) {
            $this->rsa = $this->input;
        }
        return $ok;
    }
}
