<?php

namespace WonderGame\EsUtility\Crontab\Driver;

/**
 * 已下线：原通过 HTTP 请求 {CRONTAB.url}/api/crontab/list、/update 读写 crontab 表。
 * 一旦被配置启用会在启动时直接抛异常，避免静默失效。
 */
class Http implements Interfaces
{
    public function list(): array
    {
        throw new \Exception('CRONTAB HTTP 驱动已下线，请使用 Mysql 或 Orm 驱动');
    }

    public function update(int $id, int $status)
    {
        throw new \Exception('CRONTAB HTTP 驱动已下线，请使用 Mysql 或 Orm 驱动');
    }

    protected function body($data = [])
    {
        throw new \Exception('CRONTAB HTTP 驱动已下线，请使用 Mysql 或 Orm 驱动');
    }
}
