<?php

namespace WonderGame\EsUtility\HttpController\Api;

/**
 * 已下线：原 list()/update() 允许通过 HTTP（md5/rsa 加密报文）远程读取和修改 crontab 表。
 * 保留空 trait 仅用于兼容可能存在的 use 引用，任何请求在 onRequest 阶段直接 404。
 */
trait CrontabTrait
{
    protected function onRequest(?string $action): ?bool
    {
        $this->writeJson(404, null, 'NOT FOUND');
        return false;
    }
}
