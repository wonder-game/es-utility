<?php

namespace WonderGame\EsUtility;

use EasySwoole\Component\Di;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\SysConst;
use EasySwoole\EasySwoole\Trigger;
use EasySwoole\Http\Message\Stream;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use EasySwoole\I18N\I18N;
use EasySwoole\ORM\DbManager;
use EasySwoole\Spl\SplBean;
use EasySwoole\Trigger\TriggerInterface;
use WonderGame\EsUtility\Common\Classes\CtxRequest;
use WonderGame\EsUtility\Common\Classes\ExceptionTrigger;
use WonderGame\EsUtility\Common\Classes\LamUnit;
use WonderGame\EsUtility\Common\Http\Code;
use WonderGame\EsUtility\HttpTracker\Index as HttpTracker;

class EventInitialize extends SplBean
{
    /**
     * @var TriggerInterface
     */
    protected $ExceptionTrigger = ExceptionTrigger::class;

    /**
     * @var string[]
     */
    protected $configDir = [EASYSWOOLE_ROOT . '/App/Common/Config'];

    /**
     * @var array
     */
    protected $mysqlConfig = null;

    protected $redisConfig = null;

    protected $mysqlOnQueryOpen = true;
    protected $mysqlOnQueryFunc = [
        '_before_func' => null, // 前置
        '_save_log' => true, // 保存日志
        '_save_sql' => null, // 自定义保存
        '_after_func' => null, // 后置
    ];

    protected $languageConfig = null;

    protected $httpOnRequestOpen = true;
    protected $httpOnRequestFunc = [
        '_before_func' => null, // 前置
        '_after_func' => null, // 后置
    ];

    protected $httpAfterRequestOpen = true;
    protected $httpAfterRequestFunc = [
        '_before_func' => null, // 前置
        '_after_func' => null, // 后置
    ];

    /**
     * 开启链路追踪，string-根节点名称, empty=false 不开启
     * @var null | string
     */
    protected $httpTracker = null;
    protected $httpTrackerConfig = [];

    /**
     * Http全局异常处理器（控制器之外抛出的异常，如全局 onRequest/afterRequest 回调出错、控制器 onException 自身出错）
     * null-使用组件内置处理器；callable-自定义处理器，签名同 SysConst::HTTP_EXCEPTION_HANDLER；false-不注册，沿用框架默认
     * 注意：框架默认处理器会把异常信息与堆栈直接输出给客户端，不建议设为 false
     * @var null|false|callable
     */
    protected $httpExceptionHandler = null;

    /**
     * 设置属性默认值
     * @return void
     */
    protected function initialize(): void
    {
        $this->mysqlConfig = config('MYSQL');
        $this->redisConfig = config('REDIS');
        $this->languageConfig = config('LANGUAGES') ?: [];
    }

    public function run()
    {
        $this->registerConfig();

        // 数据可能依赖新配置
        $this->initialize();

        $this->registerExceptionTrigger();
        $this->registerMysqlPool();
        $this->registerRedisPool();
        $this->registerMysqlOnQuery();
        $this->registerI18n();
        $this->registerHttpOnRequest();
        $this->registerAfterRequest();
        $this->registerHttpExceptionHandler();
    }

    /**
     * 注册异常处理器
     * @return void
     */
    protected function registerExceptionTrigger()
    {
        if ($this->ExceptionTrigger && class_exists($this->ExceptionTrigger)) {
            $className = $this->ExceptionTrigger;
            $class = new $className();
            \EasySwoole\EasySwoole\Trigger::getInstance($class);
        }
    }

    /**
     * 加载项目配置
     * @return void
     */
    protected function registerConfig()
    {
        if ( ! $arr = $this->configDir) {
            return;
        }
        settype($arr, 'array');

        // env config 优先级最高
        $config = Config::getInstance()->toArray();

        // 越靠前优先级越高
        foreach ($arr as $item) {
            // 只允许目录
            if ( ! is_dir($item)) {
                continue;
            }

            // 遍历,同级配置文件不区分优先级，请自行保证同级配置安全
            $scanResult = scandir($item);
            foreach ($scanResult as $files) {
                if (in_array($files, ['.', '..'])) {
                    continue;
                }
                $realPath = rtrim($item, '/') . '/' . $files;
                if (is_file($realPath) && ($_cfg = include_once($realPath)) && is_array($_cfg)) {
                    $config = array_merge_multi($_cfg, $config);
                }
            }
        }

        Config::getInstance()->load($config);
    }

    /**
     * 注册MySQL连接池
     * @return void
     */
    protected function registerMysqlPool()
    {
        $config = $this->mysqlConfig;
        if ( ! is_array($config)) {
            return;
        }
        foreach ($config as $mname => $mvalue) {
            DbManager::getInstance()->addConnection(
                // 用带连接名的连接类：建连失败的异常消息里能看出是哪个池（sdk/log/admin...）连不上，见 MysqlPool::createObject()
                new \WonderGame\EsUtility\Common\Classes\MysqlConnection(new \EasySwoole\ORM\Db\Config($mvalue), $mname),
                $mname
            );
        }
    }

    /**
     * 注册Redis连接池
     * @return void
     * @throws \EasySwoole\RedisPool\Exception\Exception
     * @throws \EasySwoole\RedisPool\RedisPoolException
     */
    protected function registerRedisPool()
    {
        $config = $this->redisConfig;
        if ( ! is_array($config)) {
            return;
        }
        foreach ($config as $rname => $rvalue) {
            $RedisPoolConfig = \EasySwoole\RedisPool\RedisPool::getInstance()->register(
                new \EasySwoole\Redis\Config\RedisConfig($rvalue),
                $rname
            );
            // 排序，maxObjectNum > minObjectNum
            ksort($rvalue);
            foreach ($rvalue as $key => $value) {
                $method = 'set' . ucfirst($key);
                if (method_exists($RedisPoolConfig, $method)) {
                    call_user_func([$RedisPoolConfig, $method], $value);
                }
            }
        }
    }

    /**
     * 注册MySQL全局OnQuery回调
     * @return void
     */
    protected function registerMysqlOnQuery()
    {
        if ( ! $this->mysqlOnQueryOpen) {
            return;
        }
        DbManager::getInstance()->onQuery(
            function (\EasySwoole\ORM\Db\Result $result, \EasySwoole\Mysqli\QueryBuilder $builder, $start) {
                // 前置
                if (is_callable($this->mysqlOnQueryFunc['_before_func'])) {
                    // 返回false不继续运行
                    if ($this->mysqlOnQueryFunc['_before_func']($result, $builder, $start) === false) {
                        return;
                    }
                }
                $sql = $builder->getLastQuery();
                if (empty($sql)) {
                    return;
                }

                // 除非显示声明_save_log不记录日志
                if ( ! isset($this->mysqlOnQueryFunc['_save_log']) || $this->mysqlOnQueryFunc['_save_log'] !== false) {
                    trace($sql, 'info', 'sql');
                }

                // 不记录的SQL，表名
                $logtable = config('NOT_WRITE_SQL.table');
                if (is_array($logtable)) {
                    foreach ($logtable as $v) {
                        if (
                            strpos($sql, "`$v`")
                            ||
                            // 支持  XXX*这种模糊匹配
                            (strpos($v, '*') && strpos($sql, '`' . str_replace('*', '', $v)))
                        ) {
                            return;
                        }
                    }
                }
                // 不记录的SQL，正则
                $not = config('NOT_WRITE_SQL.pattern');
                if (is_array($not)) {
                    foreach ($not as $pattern) {
                        if (preg_match($pattern, $sql)) {
                            return;
                        }
                    }
                }

                if (is_callable($this->mysqlOnQueryFunc['_save_sql'])) {
                    $this->mysqlOnQueryFunc['_save_sql']($sql);
                } else {
                    /** @var \App\Model\Admin\LogSql $Log */
                    $Log = model_admin('LogSql');
                    $Log->sqlWriteLog($sql);
                }

                // 后置
                if (is_callable($this->mysqlOnQueryFunc['_after_func'])) {
                    $this->mysqlOnQueryFunc['_after_func']($result, $builder, $start);
                }
            }
        );
    }

    /**
     * 注册I18n国际化
     * @return void
     */
    protected function registerI18n()
    {
        $languages = $this->languageConfig;
        if ( ! is_array($languages)) {
            return;
        }
        foreach ($languages as $lang => $language) {
            $className = $language['class'];
            if ( ! class_exists($className)) {
                continue;
            }
            I18N::getInstance()->addLanguage(new $className(), $lang);
            empty($language['default']) or I18N::getInstance()->setDefaultLanguage($lang);
        }
    }

    /**
     * 注册Http全局Request回调
     * @return void
     */
    protected function registerHttpOnRequest()
    {
        if ( ! $this->httpOnRequestOpen) {
            return;
        }
        Di::getInstance()->set(
            SysConst::HTTP_GLOBAL_ON_REQUEST,
            function (Request $request, Response $response) {
                // 前置
                if (is_callable($this->httpOnRequestFunc['_before_func'])) {
                    // 返回false终止本次Request
                    if ($this->httpOnRequestFunc['_before_func']($request, $response) === false) {
                        return false;
                    }
                }
                // 自定义协程单例Request
                CtxRequest::getInstance()->request = $request;

                LamUnit::setI18n($request);

                $isTracker = ! is_null($this->httpTracker);
                // 不记录的path
                if (is_array($this->httpTrackerConfig['ignore_path']) && in_array($request->getUri()->getPath(), $this->httpTrackerConfig['ignore_path'])) {
                    $isTracker = false;
                }
                if ($isTracker) {
                    $repeated = intval(stripos($request->getHeaderLine('user-agent'), ';HttpTracker') !== false);
                    // 开启链路追踪
                    $point = HttpTracker::getInstance($this->httpTrackerConfig)->createStart($this->httpTracker);
                    $point && $point->setStartArg(
                        HttpTracker::startArgsRequest($request, ['repeated' => $repeated])
                    );
                }

                // 后置
                if (is_callable($this->httpOnRequestFunc['_after_func'])) {
                    $return = $this->httpOnRequestFunc['_after_func']($request, $response);
                    // 如果返回bool，则直接使用
                    if (is_bool($return)) {
                        return $return;
                    }
                }
                return true;
            }
        );
    }

    protected function registerAfterRequest()
    {
        if ( ! ($this->httpAfterRequestOpen || ! is_null($this->httpTracker))) {
            return;
        }

        Di::getInstance()->set(
            SysConst::HTTP_GLOBAL_AFTER_REQUEST,
            function (Request $request, Response $response) {
                // 前置
                if (is_callable($this->httpAfterRequestFunc['_before_func'])) {
                    // 返回false结束运行
                    if ($this->httpAfterRequestFunc['_before_func']($request, $response) === false) {
                        return;
                    }
                }

                $isTracker = ! is_null($this->httpTracker);
                // 不记录的path
                if (is_array($this->httpTrackerConfig['ignore_path']) && in_array($request->getUri()->getPath(), $this->httpTrackerConfig['ignore_path'])) {
                    $isTracker = false;
                }
                if ($isTracker) {
                    $point = HttpTracker::getInstance()->startPoint();
                    $point && $point->setEndArg(HttpTracker::endArgsResponse($response))->end();
                }

                // 后置
                if (is_callable($this->httpAfterRequestFunc['_after_func'])) {
                    $this->httpAfterRequestFunc['_after_func']($request, $response);
                }
            }
        );
    }

    /**
     * 注册Http全局异常处理器，替换框架默认处理器，避免异常信息与堆栈泄露给客户端
     * 项目在 run() 之后再设置 SysConst::HTTP_EXCEPTION_HANDLER 会覆盖这里的注册
     * @return void
     */
    protected function registerHttpExceptionHandler()
    {
        if ($this->httpExceptionHandler === false) {
            return;
        }
        // 项目已自行注册的不覆盖
        if (is_callable(Di::getInstance()->get(SysConst::HTTP_EXCEPTION_HANDLER))) {
            return;
        }
        $handler = is_callable($this->httpExceptionHandler)
            ? $this->httpExceptionHandler
            : [static::class, 'httpExceptionHandler'];
        Di::getInstance()->set(SysConst::HTTP_EXCEPTION_HANDLER, $handler);
    }

    /**
     * 内置Http全局异常处理器：完整异常只写日志与告警，客户端只收到不含堆栈的统一JSON
     * @param \Throwable $throwable
     * @param Request $request
     * @param Response $response
     * @return void
     */
    public static function httpExceptionHandler(\Throwable $throwable, Request $request, Response $response)
    {
        try {
            Trigger::getInstance()->throwable($throwable);
        } catch (\Throwable $e) {
            // 告警失败不能影响响应输出
        }

        if ($response->isEndResponse()) {
            return;
        }

        $code = (int)$throwable->getCode();
        $data = [
            'code' => $code > 0 ? $code : Code::CODE_INTERNAL_SERVER_ERROR,
            'result' => null,
            'msg' => exception_message($throwable),
        ];
        // 丢弃已写入的部分响应（如 afterRequest 阶段出错时已有正常响应内容），避免与错误信息拼接
        $response->withBody(new Stream(''));
        $response->write(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $response->withHeader('Content-type', 'application/json;charset=utf-8');
        // 与框架默认处理器一致返回500，第三方回调（支付通知等）可据此重试
        $response->withStatus(Code::CODE_INTERNAL_SERVER_ERROR);
    }
}
