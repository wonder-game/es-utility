<?php

namespace WonderGame\EsUtility\Common\Classes;

use EasySwoole\Mysqli\QueryBuilder;
use EasySwoole\ORM\Db\MysqliClient as BaseMysqliClient;
use EasySwoole\ORM\Db\Result;

/**
 * 带错误状态清理的连接池 MySQL 客户端
 *
 * EasySwoole\Mysqli\Client::rawQuery() 在 SQL 报错时会直接抛异常，而 MysqliClient::query() 里
 * 读取并重置 Swoole 客户端 errno/error 的代码位于 rawQuery 之后，异常直接跳过了这段清理。
 * 连接归还池中再被取出执行下一条 SQL 时，Swoole\Coroutine\MySQL 上还保留着上一条 SQL 的
 * errno/error，会被误当成当前 SQL 的错误（如 SELECT / INSERT user_name 报上一个连接的 Duplicate entry）。
 *
 * 这里在 query()/reset() 的 finally 里统一清掉连接上的错误状态，避免污染池中的连接。
 * 注册见 MysqlPool::createObject()
 */
class MysqlClient extends BaseMysqliClient
{
    public function query(QueryBuilder $builder, bool $rawQuery = false): Result
    {
        try {
            return parent::query($builder, $rawQuery);
        } finally {
            $this->clearErrorState();
        }
    }

    public function reset()
    {
        parent::reset();
        $this->clearErrorState();
    }

    /**
     * 清理 Swoole\Coroutine\MySQL 上残留的错误状态
     */
    protected function clearErrorState()
    {
        $client = $this->mysqlClient();
        if ($client) {
            $client->errno = 0;
            $client->error = '';
            $client->insert_id = 0;
            $client->affected_rows = 0;
        }
    }
}
