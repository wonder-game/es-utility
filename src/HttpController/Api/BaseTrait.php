<?php

namespace WonderGame\EsUtility\HttpController\Api;

use WonderGame\EsUtility\Common\Classes\LamOpenssl;

trait BaseTrait
{
    protected $rsa = [];

    protected function onRequest(?string $action): ?bool
    {
        return parent::onRequest($action)
            && ($this->input['encry'] == 'md5' ? $this->_checkMd5Sign() : $this->_checkRsaSign());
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
        $this->rsa = $payload;
        return true;
    }

    protected function _checkMd5Sign()
    {
        $this->rsa = $this->input;
        // 验签取原始参数，不用 $this->input（可能被 httpOnRequestFunc 改写过），见 request_raw_params
        // lan_sign_verify 同时兼容新规则与旧规则 md5(encry.time.apikey)
        return lan_sign_verify(request_raw_params($this->request()));
    }
}
