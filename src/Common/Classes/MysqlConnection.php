<?php

namespace WonderGame\EsUtility\Common\Classes;

use EasySwoole\ORM\Db\Config;
use EasySwoole\ORM\Db\Connection;
use EasySwoole\ORM\Db\MysqlPool as BaseMysqlPool;

/**
 * 带连接名的 MySQL 连接
 * 仅用于把连接名传给 MysqlPool，供建连失败的异常消息标识是哪个库
 * 注册见 EventInitialize::registerMysqlPool()
 */
class MysqlConnection extends Connection
{
    /** @var string 连接名 */
    protected $name;

    public function __construct(Config $config, string $name = '')
    {
        parent::__construct($config);
        $this->name = $name;
    }

    protected function getPool(): BaseMysqlPool
    {
        if ( ! $this->pool) {
            $this->pool = new MysqlPool($this->config, $this->name);
        }
        return $this->pool;
    }
}
