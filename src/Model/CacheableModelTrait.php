<?php

namespace WonderGame\EsUtility\Model;

use WonderGame\EsUtility\Common\Classes\LocalCache;
use WonderGame\EsUtility\Common\Classes\ServerTuning;
use WonderGame\EsUtility\Common\OrmCache\Strings;

/**
 * 单行配置类模型的本地缓存（package / game 等「读极频繁、写极少」的表）
 *
 * 取数顺序：协程 memo → 进程级 L1 → Redis → MySQL，逐层兜底。
 *  - 协程 memo：同一请求内重复读同一个主键只往下走一次，请求结束随协程销毁自动释放
 *  - 进程级 L1：每个 worker 一份，跨请求共享，由 LocalCache 提供单飞与陈旧值兜底
 *  - 主键白名单：整表 id 定期刷新，随机主键刷量时不会每个 id 都打一次 Redis/MySQL 并写入穿透标识
 *
 * 用法：项目里按库建一个基类 use 本 trait，再让具体模型继承它，例如：
 * <code>
 *   abstract class CacheableBase extends Base
 *   {
 *       use \WonderGame\EsUtility\Model\CacheableModelTrait;
 *   }
 *
 *   class Package extends CacheableBase
 *   {
 *       protected function setBaseTraitProtected()
 *       {
 *           parent::setBaseTraitProtected();
 *           $this->localCachePrefix  = 'package';
 *           $this->localCacheTtl     = 5;
 *           $this->localCacheIdsTtl  = 10;
 *       }
 *   }
 * </code>
 *
 * 注意：
 *  - 使用本 trait 的类不要再单独 use Strings，cacheGet/cacheDel 已在这里接管，重复 use 会方法冲突
 *  - 进程级 L1 只在 ServerTuning::onWorkerStart 标记过的 HTTP worker 中启用
 *  - 后台改配置后，其它 worker 的 L1 最多 $localCacheTtl 秒后才生效
 *
 * @extends \EasySwoole\ORM\AbstractModel
 */
trait CacheableModelTrait
{
    use Strings {
        cacheGet as private traitCacheGet;
        cacheDel as private traitCacheDel;
    }

    /**
     * 进程级 L1 缓存有效期（秒），决定后台改配置后最多多久全量生效
     * @var int
     */
    protected int $localCacheTtl = 5;

    /**
     * 主键白名单缓存有效期（秒），新建记录最多这么久后可用
     * @var int
     */
    protected int $localCacheIdsTtl = 10;

    /**
     * 是否启用主键白名单。关闭后随机主键会直接打穿到 Redis
     * @var bool
     */
    protected bool $localCacheCheckId = true;

    /**
     * L1 缓存 key 前缀（如 package / game）。留空则回退到表名
     * 最终缓存名会再拼上连接名，同一进程里不同库的同名表不会互相串
     * @var string
     */
    protected string $localCachePrefix = '';

    /**
     * 读取单行配置（带协程 memo 与进程级 L1）
     * @param int|string|array $id 标量时走本地缓存，数组条件（唯一索引查询）走原逻辑
     * @param bool|null $mergeExt 是否合并 extension 字段，null 取模型默认值
     * @return array|false|mixed
     */
    public function cacheGet($id, $mergeExt = null)
    {
        // 数组条件不做本地缓存，交给原逻辑
        if ( ! is_scalar($id)) {
            return $this->traitCacheGet($id, $mergeExt);
        }

        // HTTP worker：进程级 L1，跨请求共享
        if (ServerTuning::isHttpWorker()) {
            return $this->localCacheGet((int)$id, $mergeExt);
        }

        // 非协程环境（CLI 脚本、消费者进程）没有协程上下文，不做 memo
        if ($mergeExt !== null || \Swoole\Coroutine::getCid() <= 0) {
            return $this->traitCacheGet($id, $mergeExt);
        }

        // 请求内 memo：包括 false 也缓存，避免同一请求内反复穿透
        // 附带过期时间，防止消费者进程的长生命周期协程一直持有旧数据
        $context = \Swoole\Coroutine::getContext();
        $memoKey = $this->localCacheMemoKey($id);
        if (isset($context[$memoKey])) {
            $memo = $context[$memoKey];
            if ($memo[1] > time()) {
                return $memo[0];
            }
            unset($context[$memoKey]);
        }

        $data = $this->traitCacheGet($id, $mergeExt);
        $context[$memoKey] = [$data, time() + $this->localCacheTtl];
        return $data;
    }

    /**
     * 配置变更后清缓存：协程 memo + 本 worker 的 L1 + 主键白名单
     * 其它 worker 的 L1 只能等 $localCacheTtl 到期
     * @param int|string|array $id
     * @return mixed
     */
    public function cacheDel($id)
    {
        if (is_scalar($id)) {
            if (\Swoole\Coroutine::getCid() > 0) {
                // unset 只能作用于变量，不能直接作用于函数返回值
                $context = \Swoole\Coroutine::getContext();
                unset($context[$this->localCacheMemoKey($id)]);
            }

            $keyId = (int)$id;
            // mergeExt 只有开/关两种取值，两份都清
            LocalCache::delete($this->localCacheKey($keyId, 0));
            LocalCache::delete($this->localCacheKey($keyId, 1));
            // 新增主键要让白名单尽快刷新，否则新记录要等 $localCacheIdsTtl 秒才可读
            LocalCache::delete($this->localCacheIdsKey());
        }

        return $this->traitCacheDel($id);
    }

    /**
     * 进程级 L1 读取
     * @param int $id
     * @param bool|null $mergeExt
     * @return array|false
     */
    protected function localCacheGet(int $id, $mergeExt = null)
    {
        if ($id <= 0 || ($this->localCacheCheckId && ! $this->localCacheIdExists($id))) {
            return false;
        }

        $merge = intval(is_null($mergeExt) ? $this->mergeExt : $mergeExt);

        return LocalCache::remember(
            $this->localCacheKey($id, $merge),
            $this->localCacheTtl,
            function () use ($id, $mergeExt) {
                return $this->traitCacheGet($id, $mergeExt);
            }
        );
    }

    /**
     * 主键是否存在。整表 id 缓存 $localCacheIdsTtl 秒，防止随机主键刷量打穿缓存
     * 加载失败时放行，交给原有的 Redis 缓存 + 穿透标识逻辑
     * @param int $id
     * @return bool
     */
    protected function localCacheIdExists(int $id): bool
    {
        $key = $this->localCacheIdsKey();

        try {
            $ids = LocalCache::remember($key, $this->localCacheIdsTtl, function () {
                return array_flip(array_map('intval', $this->_clone()->column('id') ?: []));
            });
        } catch (\Throwable $e) {
            trace_limit($key, "加载主键列表失败：{$e->getMessage()}", 'error');
            return true;
        }

        return empty($ids) || isset($ids[$id]);
    }

    /**
     * L1 缓存 key
     * @param int $id
     * @param int $merge
     * @return string
     */
    protected function localCacheKey(int $id, int $merge): string
    {
        return $this->localCacheName() . "-$id-$merge";
    }

    /**
     * 主键白名单 key
     * @return string
     */
    protected function localCacheIdsKey(): string
    {
        return $this->localCacheName() . '-ids';
    }

    /**
     * 协程 memo key，按缓存名隔离，避免 package 与 game、不同库的同名表同 id 互相串
     * @param int|string $id
     * @return string
     */
    protected function localCacheMemoKey($id): string
    {
        return '__local_cache_' . $this->localCacheName() . "_$id";
    }

    /**
     * 缓存名：连接名 + 前缀（未配置前缀时回退到表名）
     * @return string
     */
    protected function localCacheName(): string
    {
        return $this->connectionName . ':' . ($this->localCachePrefix ?: $this->getTableName());
    }
}
