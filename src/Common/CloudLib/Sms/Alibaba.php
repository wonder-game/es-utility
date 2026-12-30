<?php

namespace WonderGame\EsUtility\Common\CloudLib\Sms;

use AlibabaCloud\SDK\Dysmsapi\V20170525\Dysmsapi;
use AlibabaCloud\SDK\Dysmsapi\V20170525\Models\SendSmsRequest;
use AlibabaCloud\Tea\Exception\TeaError;
use AlibabaCloud\Tea\Utils\Utils\RuntimeOptions;
use Darabonba\OpenApi\Models\Config;

/**
 * composer require alibabacloud/dysmsapi-20170525
 * @document https://api.aliyun.com/document/Dysmsapi/2017-05-25/SendSms?spm=5176.25163407.overview-index-9c3d4_4cfbe_0.20.72e42ec8C2XqTO
 */
class Alibaba extends Base
{
    protected $accessKeyId = '';

    protected $accessKeySecret = '';

    protected $endpoint = 'dysmsapi.aliyuncs.com';

    protected $signName = '';

    protected $templateCode = '';

    protected $phoneNumbers = '';

    protected $templateParam = '';

    public function send($to = [], array $params = [], bool $ingo = false)
    {
        $type = $params['type'];
        $parentId = $ingo ? ($params['parentId'] ?: '') : null;
        unset($params['type'], $params['parentId']);

        $this->phoneNumbers = implode(',', is_string($to) ? [$to] : $to);
        $this->templateParam = json_encode($params);

        $log = repeat_array_keys(get_object_vars($this), ['accessKeyId', 'accessKeySecret'], 5);
        $endFn = http_tracker('SDK:SMS', [
            'url' => '__ALI_SMS__',
            'POST' => $log,
            'method' => 'POST',
        ], $parentId);

        try {
            $Runtime = new RuntimeOptions();
            $templateCode = is_array($this->templateCode) ? ($this->templateCode[$type] ?? $this->templateCode['-1']) : $this->templateCode;
            // 提交给阿里云的参数，dev/压测时也用它转投到 PRES_URL
            $data = [
                'phoneNumbers' => $this->phoneNumbers,
                'signName' => $this->signName,
                'templateCode' => $templateCode,
                'templateParam' => $this->templateParam,
            ];
            $Request = new SendSmsRequest($data);
            $Config = new Config([
                "accessKeyId" => $this->accessKeyId,
                "accessKeySecret" => $this->accessKeySecret
            ]);
            // 访问的域名
            $Config->endpoint = $this->endpoint;
            $Client = new Dysmsapi($Config);

            // dev/压测环境只转投到 PRES_URL、不调真实云商，规则见 pres_forward()
            if (pres_forward('sms_alibaba', $data)) {
                $endFn('env: dev|stress Alibaba ok');
                return true;
            }

            $resp = $Client->sendSmsWithOptions($Request, $Runtime);
            $arr = $resp->toMap();
            $endFn($arr, 200);

            $isSuccess = $resp->body->code === 'OK';

            if ( ! $isSuccess) {
                notice_limit(__METHOD__ . ':' . __LINE__, '阿里云短信发送失败: ' . $resp->body->message . ' 号码:' . $this->phoneNumbers);
            }
            return $isSuccess;
        } catch (\Exception $error) {
            if ( ! ($error instanceof TeaError)) {
                $error = new TeaError([], $error->getMessage(), $error->getCode(), $error);
            }

            is_callable($endFn) && $endFn($error->__toString(), $error->getCode());
            notice_limit(__METHOD__ . ':' . __LINE__, '阿里云短信发送失败: ' . $error->__toString() . ' 号码:' . $this->phoneNumbers);
            return false;
        }
    }
}
