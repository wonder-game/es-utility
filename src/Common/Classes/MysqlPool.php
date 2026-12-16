<?php

namespace WonderGame\EsUtility\Common\Classes;

use EasySwoole\Mysqli\Config as MysqlConfig;
use EasySwoole\ORM\Db\Config;
use EasySwoole\ORM\Db\MysqlPool as BaseMysqlPool;
use EasySwoole\ORM\Db\MysqliClient;
use EasySwoole\ORM\Exception\Exception;

/**
 * 带连接池名称的 MySQL 连接池
 * 连接失败时把池名（连接名）、host、库名写进异常消息，否则 AbstractPool 抛出的
 * "initObject fail after 3 times" 看不出是哪个库连不上
 * 注册见 EventInitialize::registerMysqlPool()
 */
class MysqlPool extends BaseMysqlPool
{
    /** @var string 连接名（DbManager 注册时使用的池名，如 sdk、log、admin） */
    protected $name;

    public function __construct(Config $conf, string $name = '')
    {
        $this->name = $name;
        parent::__construct($conf);
    }

    /**
     * 覆盖 AbstractPool::getObj()：AbstractPool 在递归重试时会把每一层的异常消息拼成
     * "initObject fail after 3 times case initObject fail ... case 原始错误"，出现重复前缀。
     * 这里捕获后用正则把重复前缀折叠成一个，只保留最深层的原始连接错误消息。
     */
    public function getObj(float $timeout = null, int $tryTimes = 3)
    {
        try {
            return parent::getObj($timeout, $tryTimes);
        } catch (\Throwable $e) {
            $msg = preg_replace('/^(initObject fail after 3 times ?(?:case )?)+/', 'initObject fail after 3 times: ', $e->getMessage());
            throw new \EasySwoole\Pool\Exception\Exception($msg);
        }
    }

    protected function createObject()
    {
        /** @var Config $config */
        $config = $this->getConfig();
        $client = new MysqliClient(new MysqlConfig($config->toArray()));
        if ($client->connect()) {
            $client->__lastPingTime = 0;
            return $client;
        }

        $error = $client->mysqlClient()->connect_error ?: 'connect failed';
        $name = $this->name ?: 'unknown';
        throw new Exception("mysql pool [{$name}] {$config->getHost()}:{$config->getPort()} db={$config->getDatabase()} connect fail: {$error}");
    }
}
