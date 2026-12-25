<?php

namespace WonderGame\EsUtility\Crontab\Driver;

use EasySwoole\HttpClient\HttpClient;
use WonderGame\EsUtility\Common\Classes\LamOpenssl;

class Http implements Interfaces
{
    public function list(): array
    {
        $url = rtrim(config('CRONTAB.url'), '/') . '/api/crontab/list';
        $array = hcurl($url, $this->body(config('CRONTAB.post') ?: []));
        return $array['result'] ?? [];
    }

    public function update(int $id, int $status)
    {
        $url = rtrim(config('CRONTAB.url'), '/') . '/update';
        hcurl($url, $this->body([
            'id' => $id,
            'status' => $status
        ]));
        return true;
    }

    protected function body($data = [])
    {
        switch (strtolower($data['encry'] = config('CRONTAB.encry'))) {
            case 'rsa':
                $openssl = LamOpenssl::getInstance();
                // 明文里带签名、时间戳和随机串，接收方解密后要校验，防止只用公钥加密伪造报文
                $data['_time'] = time();
                $data['nonce'] = bin2hex(random_bytes(16));
                $data['sign'] = lan_sign($data);
                return [
                    'encry' => $data['encry'],
                    config('RSA.key') => $openssl->encrypt(json_encode($data))
                ];

            case 'md5':
                $data['_time'] = time();
                $data['nonce'] = bin2hex(random_bytes(16));
                // 必须与接收方 lan_sign_verify 一致：先 http_build_query/parse_str 归一化再签名
                $data['sign'] = lan_sign($data);
                return $data;

            default:
                throw new \Exception('Error configuration: CRONTAB.encry');
        }
    }
}
