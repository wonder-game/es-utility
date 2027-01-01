<?php

use Czdb\DbSearcher;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Logger;
use EasySwoole\EasySwoole\Task\TaskManager;
use EasySwoole\Http\Request;
use EasySwoole\I18N\I18N;
use EasySwoole\ORM\AbstractModel;
use EasySwoole\ORM\Db\MysqliClient;
use EasySwoole\ORM\DbManager;
use EasySwoole\Redis\Redis;
use EasySwoole\RedisPool\RedisPool;
use EasySwoole\Spl\SplArray;
use EasySwoole\Task\Task;
use Swoole\Coroutine;
use Swoole\Runtime;
use WonderGame\EsUtility\Common\Classes\Breaker;
use WonderGame\EsUtility\Common\Classes\CtxRequest;
use WonderGame\EsUtility\Common\Classes\HttpRequest;
use WonderGame\EsUtility\Common\Classes\LamJwt;
use WonderGame\EsUtility\Common\Classes\LamOpenssl;
use WonderGame\EsUtility\Common\Classes\LocalCache;
use WonderGame\EsUtility\Common\Classes\Mysqli;
use WonderGame\EsUtility\Common\Classes\ServerTuning;
use WonderGame\EsUtility\Common\CloudLib\Captcha\CaptchaInterface;
use WonderGame\EsUtility\Common\CloudLib\Cdn\CdnInterface;
use WonderGame\EsUtility\Common\CloudLib\Dns\DnsInterface;
use WonderGame\EsUtility\Common\CloudLib\Email\EmailInterface;
use WonderGame\EsUtility\Common\CloudLib\Sms\SmsInterface;
use WonderGame\EsUtility\Common\CloudLib\Storage\StorageInterface;
use WonderGame\EsUtility\Common\Exception\HttpParamException;
use WonderGame\EsUtility\Common\Http\Code;
use WonderGame\EsUtility\Common\OrmCache\Strings;
use WonderGame\EsUtility\HttpTracker\Index as HttpTracker;
use WonderGame\EsUtility\Notify\DingTalk\Message\Markdown;
use WonderGame\EsUtility\Notify\DingTalk\Message\Text;
use WonderGame\EsUtility\Notify\EsNotify;
use WonderGame\EsUtility\Notify\Feishu\Message\Card;
use WonderGame\EsUtility\Notify\Feishu\Message\Text as FeishuText;
use WonderGame\EsUtility\Notify\Feishu\Message\Textarea;
use WonderGame\EsUtility\Notify\WeChat\Message\Notice;
use WonderGame\EsUtility\Task\Notice as NoticeTask;


if ( ! function_exists('is_super')) {
    /**
     * 是否超级管理员
     * @param int $rid
     * @return bool
     */
    function is_super($rid = null)
    {
        $super = sysinfo('super');
        return $super && is_array($super) && in_array($rid, $super);
    }
}


if ( ! function_exists('find_model')) {
    /**
     * @param string $name
     * @param bool $throw
     * @return string|null
     * @throws Exception
     */
    function find_model($name, $throw = true)
    {
        if ( ! $namespaces = config('MODEL_NAMESPACES')) {
            $namespaces = ['\\App\\Model'];
        }

        foreach ($namespaces as $namespace) {
            $className = rtrim($namespace, '\\') . '\\' . ucfirst($name);
            if (class_exists($className)) {
                return $className;
            }
        }

        if ($throw) {
            throw new \Exception("Class Not Found: $name");
        }
        return null;
    }
}

if ( ! function_exists('model')) {
    /**
     * 实例化Model
     * @param string $name Model名称
     * @param array $data
     * @param bool|numeric $inject bool:注入连接, numeric: 注入连接并切换到指定时区
     * @return AbstractModel|Strings
     */
    function model(string $name = '', array $data = [], $inject = false)
    {
        // 允许传递多级命名空间
        $space = '';
        $name = str_replace('/', '\\', $name);
        if (strpos($name, '\\')) {
            $list = explode('\\', $name);
            $name = array_pop($list);
            $space = implode('\\', array_map('ucfirst', $list)) . '\\';
        }

        $name = parse_name($name, 1);

        $subid = '';
        // 实例化XXX_xx模型
        if (strpos($name, ':')) {
            list($name, $subid) = explode(':', $name);
        }
        $tableName = $subid != '' ? parse_name($name, 0, false) . "_$subid" : '';

        $className = find_model($space . $name);

        /** @var AbstractModel $model */
        $model = new $className($data, $tableName, $subid);

        // 注入连接(连接池连接)
        if (is_bool($inject) && $inject) {
            $connectName = $model->getConnectionName();
            /** @var MysqliClient $Client */
            $Client = DbManager::getInstance()->getConnection($connectName)->defer();
            $Client->connectionName($connectName);
            $model->setExecClient($Client);
        } // 注入连接(新连接) + 切换时区
        else if (is_numeric($inject)) {
            // 请不要从连接池获取连接, 否则连接回收后会污染连接池
            $connectName = $model->getConnectionName();
            $Client = new Mysqli($connectName);
            $Client->setTimeZone($inject);
            $model->setExecClient($Client);
            Coroutine::defer(function () use ($Client) {
                $Client->close();
            });
        }
        return $model;
    }
}

if ( ! function_exists('model_admin')) {
    function model_admin(string $name = '', array $data = [], $inject = false)
    {
        return model('Admin\\' . ucfirst($name), $data, $inject);
    }
}

if ( ! function_exists('model_log')) {
    function model_log(string $name = '', array $data = [], $inject = false)
    {
        return model('Log\\' . ucfirst($name), $data, $inject);
    }
}

if ( ! function_exists('model_pay')) {
    function model_pay(string $name = '', array $data = [], $inject = false)
    {
        return model('Pay\\' . ucfirst($name), $data, $inject);
    }
}

if ( ! function_exists('model_sdk')) {
    function model_sdk(string $name = '', array $data = [], $inject = false)
    {
        return model('Sdk\\' . ucfirst($name), $data, $inject);
    }
}

if ( ! function_exists('model_service')) {
    function model_service(string $name = '', array $data = [], $inject = false)
    {
        return model('Service\\' . ucfirst($name), $data, $inject);
    }
}

if ( ! function_exists('model_attr')) {
    function model_attr(string $name = '', array $data = [], $inject = false)
    {
        return model('Attr\\' . ucfirst($name), $data, $inject);
    }
}

if ( ! function_exists('model_media')) {
    function model_media(string $name = '', array $data = [], $inject = false)
    {
        return model('Media\\' . ucfirst($name), $data, $inject);
    }
}

if ( ! function_exists('model_oper')) {
    function model_oper(string $name = '', array $data = [], $inject = false)
    {
        return model('Oper\\' . ucfirst($name), $data, $inject);
    }
}

if ( ! function_exists('config')) {
    /**
     * 获取和设置配置参数
     * @param string|array $name 参数名
     * @param mixed $value 参数值
     * @return mixed
     */
    function config($name = '', $value = null)
    {
        $Config = Config::getInstance();
        if (is_null($value) && is_string($name)) {
            return $Config->getConf($name);
        } else {
            return $Config->setConf($name, $value);
        }
    }
}


if ( ! function_exists('trace')) {
    /**
     * 记录日志信息，协程defer时写入
     * @param string|array $log log信息 支持字符串和数组
     * @param string $level 日志级别
     * @param string $category 日志类型
     * @return void|bool
     */
    function trace($log = '', $level = 'info', $category = 'debug')
    {
        is_scalar($log) or $log = json_encode($log, JSON_UNESCAPED_UNICODE);
        return Logger::getInstance()->$level($log, $category);
    }
}

if ( ! function_exists('trace_immediate')) {
    /**
     * 记录日志信息,立即写入
     * @param string|array $log log信息 支持字符串和数组
     * @param string $level 日志级别
     * @return void|bool
     */
    function trace_immediate($log = '', $level = 'info')
    {
        return trace($log, $level, 'immediate');
    }
}


if ( ! function_exists('defer_redis')) {
    /**
     * 返回redis句柄资源
     * @param string $poolname 标识
     * @return Redis
     */
    function defer_redis($poolname = 'default')
    {
        // defer方式获取连接
        return RedisPool::defer($poolname);
    }
}


if ( ! function_exists('parse_name')) {
    /**
     * 字符串命名风格转换
     * @param string $name 字符串
     * @param integer $type 转换类型  0-将Java风格转换为C的风格，即：驼峰=>下划线； 1-将C风格转换为Java的风格，即：下划线=>驼峰
     * @param bool $ucfirst 首字母是否大写（驼峰规则）
     * @return string
     */
    function parse_name($name, $type = 0, $ucfirst = true)
    {
        if ($type) {
            $name = preg_replace_callback('/_([a-zA-Z])/', function ($match) {
                return strtoupper($match[1]);
            }, $name);
            return $ucfirst ? ucfirst($name) : lcfirst($name);
        } else {
            return strtolower(trim(preg_replace('/[A-Z]/', '_\\0', $name), '_'));
        }
    }
}


if ( ! function_exists('array_merge_multi')) {
    /**
     * 多维数组合并（支持多数组）
     * @return array
     */
    function array_merge_multi(...$args)
    {
        $array = [];
        foreach ($args as $arg) {
            if (is_array($arg)) {
                foreach ($arg as $k => $v) {
                    $array[$k] = is_array($v) ? array_merge_multi($array[$k] ?? [], $v) : $v;
                }
            }
        }
        return $array;
    }
}


if ( ! function_exists('array_sort_multi')) {
    /**
     * 二维数组按某字段排序
     */
    function array_sort_multi($data = [], $fields = '', $directions = SORT_DESC, $fmt = true, $filterCols = [], $customFn = null)
    {
        if (empty($data)) {
            return [];
        }

        // 处理单字段情况（兼容旧版）
        if ( ! is_array($fields)) {
            $fields = [$fields];
            $directions = [$directions];
        } elseif ( ! is_array($directions)) {
            // 如果方向不是数组，所有字段使用相同方向
            $directions = array_fill(0, count($fields), $directions);
        }

        $sortColumns = [];
        foreach ($fields as $index => $field) {
            $sortColumns[$field] = [
                'direction' => $directions[$index] ?? SORT_DESC,
                'values' => []
            ];
        }

        // 确保所有字段的 values 数组包含所有行
        $uniqids = array_keys($data);
        foreach ($sortColumns as &$column) {
            $column['values'] = array_fill_keys($uniqids, null);
        }
        unset($column);

        foreach ($data as $uniqid => &$row) {
            foreach ($row as $key => &$value) {
                // 格式化数字（保留原逻辑）
                if ($fmt && ! in_array($key, $filterCols)) {
                    $value = format_number($value, 2, true);
                }

                // 为排序字段准备数据（去掉%符号）
                if (isset($sortColumns[$key])) {
                    $val = $value;
                    // 自定义排序
                    if ($customFn && is_callable($customFn)) {
                        $val = $customFn($key, $val);
                    }
                    $sortColumns[$key]['values'][$uniqid] = str_replace('%', '', $val);
                }
            }
            unset($value, $val);
        }
        unset($row);

        // 准备 array_multisort 参数
        $args = [];
        foreach ($fields as $field) {
            $args[] = $sortColumns[$field]['values'];
            $args[] = $sortColumns[$field]['direction'];
        }
        $args[] = &$data;

        // 执行多字段排序
        array_multisort(...$args);

        return $data;
    }
}

if ( ! function_exists('format_number')) {
    /**
     * 格式化数字或百分比
     * @param numeric|string $num 要处理的数字或百分比
     * @param numeric $prec 小数点后的精度
     * @param bool $multiply 如果是百分比是否要乘以100
     * @return numeric|string
     */
    function format_number($num, $prec = 2, $multiply = true)
    {
        if ( ! is_scalar($num)) {
            return $num;
        }
        $num = trim($num);
        $percent = false;

        // 百分比
        if (preg_match('/[0-9.]+%$/', $num)) {
            $percent = true;
            $num = ($multiply ? 100 : 1) * (float)$num;
        }
        is_numeric($num) && $num = str_replace('.00', '', sprintf("%01.{$prec}f", $num));
        return $num . ($percent ? '%' : '');
    }
}

if ( ! function_exists('listdate')) {
    /**
     * 返回两个日期之间的具体日期或月份
     *
     * @param string|int $beginday 开始日期，格式为Ymd或者Y-m-d
     * @param string|int $endday 结束日期，格式为Ymd或者Y-m-d
     * @param string|int|bool $type 类型: 1|%d|%a|true-日； 2|%m|false-月； 3-季； 4|%y-年
     * @param string $format value的格式
     * @param string $keyfmt key的格式
     * @return array
     */
    function listdate($beginday, $endday, $type = 2, $format = 'Ymd', $keyfmt = 'ymd')
    {
        $type = is_numeric($type) ? (int)$type : $type;

        $arr = [];
        // 季
        if ($type === 3) {
            // 开始的年份, 结束的年份
            $arry = [date('Y', strtotime($beginday)), date('Y', strtotime($endday))];
            // 开始的月份, 结束的月份
            $arrm = [date('m', strtotime($beginday)), date('m', strtotime($endday))];

            $quarter = ['04', '07', 10, '01'];
            $come = false; // 入栈的标识
            $by = $arry[0]; // 开始的年份
            do {
                foreach ($quarter as $k => $v) {
                    if ($arrm[0] < $v || $k == 3) {
                        $come = true;
                    }

                    $key = substr($by, 2) . str_pad($k + 1, 2, '0', STR_PAD_LEFT);

                    // 下一年度
                    if ($k == 3) {
                        ++$by;
                    }

                    if ($come) {
                        $arr[$key] = $by . $v . '01'; // p1803=>strtotime(20181001)
                    }
                }
            } while ($by <= $arry[1]);
        } // 年
        elseif ($type === 4 || $type === '%y') {
            $dif = difdate($beginday, $endday, '%y');
            $begintime = substr($beginday, 0, 4);
            for ($i = 0; $i <= $dif; ++$i) {
                $arr[$begintime - 1] = $begintime . '0101'; // p2018=>strtotime(20190101)
                ++$begintime;
            }
        } else {
            $dif = difdate($beginday, $endday, ! ($type === 2 || $type === '%m' || $type === false));
            // 日期 p180302=>strtotime(20180303)
            if ($type === true || $type === 1 || $type === '%d') {
                $unit = 'day';
            } // 月份 p1803=>strtotime(20180401)
            else {
                $unit = 'month';
            }

            $begintime = strtotime(date($format, strtotime($beginday)));
            for ($i = 0; $i <= $dif; ++$i) {
                $key = strtotime("+$i $unit", $begintime);
                $arr[date($keyfmt ?: 'ymd', $key - 3600 * 24)] = date($format, $key);
            }
            // 如果想要将下标变为自增
            if ( ! $keyfmt) {
                $arr = array_values($arr);
            }
        }
        return $arr;
    }
}


if ( ! function_exists('difdate')) {
    /**
     * 计算两个日期之间的间隔(天、月、年等)
     *
     * @param string $beginday 开始时间
     * @param string|null $endday 结束时间
     * @param string|bool $format 间隔类型：%y-年；%m|false-月；%a|true-天；
     * @return int
     */
    function difdate($beginday, $endday, $format = '%a')
    {
        if (is_bool($format)) {
            $format = $format === true ? '%a' : '%m';
        }
        /** @var DateInterval $interval */
        $interval = date_diff(date_create($beginday), date_create($endday));
        return $format === '%m' ? (($interval->format('%y') * 12) + $interval->format('%m')) : $interval->format($format);
    }
}

if ( ! function_exists('get_token')) {
    /**
     * 生成jwt值并返回
     * @param array|int $id
     * @param string|null $expire 有效期（秒）
     * @return string
     */
    function get_token($id, $expire = null)
    {
        return LamJwt::getToken(is_array($id) ? $id : ['id' => $id], '', $expire);
    }
}

if ( ! function_exists('verify_token')) {
    /**
     * 验证jwt并读取用户信息
     * @param array $header jwt所在的数组，传[]则自动从头信息中获取
     * @param string|null|bool $key 为string类型时会校验这个key值是否非空；为null或false或空时直接返回token
     * @param array $orgs 如果有传则会进行二次校验
     */
    function verify_token($header = [], $key = 'uid', $orgs = [])
    {
        $request = CtxRequest::getInstance()->request;
        $header or $header = $request->getHeaders();
        // jwt所在的key
        $jk = config('ENCRYPT.jwtkey');
        // 优先 header；老客户端可能只能用 GET 传 token，需要兼容
        $token = $header[$jk][0] ?? null;
        if ( ! $token) {
            // 后台模块默认禁止 URL 带 token（会进访问日志和 Referer）；其它模块默认保持兼容
            // 可用 config('ENCRYPT.jwt_query') 显式开启/关闭
            $allowQuery = config('ENCRYPT.jwt_query');
            if ($allowQuery === null) {
                $allowQuery = ! (defined('APP_MODULE') && APP_MODULE === 'admin');
            }
            $allowQuery && $token = $request->getQueryParam($jk);
        }
        if ( ! $token) {
            throw new HttpParamException('缺少token', Code::CODE_BAD_REQUEST);
        }
        // 非字符串（如 ?token[]=1 这类数组探测）直接拦截：继续传给 base64_decode 会报 PHP 类型错误刷满错误日志
        // 这类请求几乎都是恶意探测，单独推一条飞书告警（带IP和参数），限频防止被刷屏
        if ( ! is_string($token)) {
            $clientIp = ip() ?: '-';
            $path = $request ? $request->getUri()->getPath() : '-';
            $query = $request ? $request->getUri()->getQuery() : '';
            $method = $request ? $request->getMethod() : '-';
            $tokenStr = is_scalar($token) ? (string)$token : json_encode($token, JSON_UNESCAPED_UNICODE);
            $region = ip_region($clientIp);
            notice_limit(
                "token_type:{$clientIp}:{$path}",
                "服务器：" . config('SERVNAME') . "\n请求方式：{$method}\n请求路径：{$path}" . ($query !== '' ? "?{$query}" : '')
                . "\n请求IP：{$clientIp}" . ($region !== '' ? "（{$region}）" : '') . "\n{$jk} 参数：{$tokenStr}",
                '疑似探测：token 参数类型非法'
            );
            // 自动拉黑
            if (function_exists('ip_hacker_add')) {
                ip_hacker_add($clientIp, 'token_type', "path:{$path} {$jk}:" . mb_substr($tokenStr, 0, 500));
            }
            throw new HttpParamException('token参数非法', Code::CODE_BAD_REQUEST);
        }
        if ( ! $key) {
            return $token;
        }
        // 验证JWT
        $jwt = LamJwt::verifyToken($token, '', false);
        is_array($jwt['data']) && $jwt['data'] = $jwt['data'] + ($jwt['data']['data'] ?? []);
        if ($jwt['status'] != 1 || empty($jwt['data'][$key])) {
            throw new HttpParamException('jwt有误', Code::CODE_UNAUTHORIZED);
        }
        // 二次校验
        if ($orgs && (empty($orgs[$key]) || $jwt['data'][$key] != $orgs[$key])) {
            throw new HttpParamException("jwt的 $key 不符:" . ($jwt['data'][$key] ?? ''), Code::CODE_PRECONDITION_FAILED);
        }

        $jwt['data']['token'] = $token;
        return $jwt['data'];
    }
}


if ( ! function_exists('ip')) {
    /**
     * 获取http客户端ip
     * 取值优先级：X-Real-IP > X-Forwarded-For 第一个有效值 > remote_addr
     * 前提：请求经过 nginx 等代理，代理会把 X-Real-IP 覆盖为真实客户端 IP；
     * 若 Swoole 端口直接暴露公网，客户端可自行伪造这两个头，必须用安全组限制只有代理能访问
     *
     * 建议采用  域名->负载->后端服，然后在后端服的nginx.conf里写上
     * # 腾讯CLB可信回源网段  七层回源业务网段100.127.0.0/16  ⊂ 健康检查网段 100.64.0.0/10
     * set_real_ip_from 100.64.0.0/10;
     * real_ip_header X-Forwarded-For;
     * real_ip_recursive on;
     *
     * @param null $Request
     * @return false|string
     */
    function ip($Request = null)
    {
        // Request继承 \EasySwoole\Http\Message\Message 皆可
        if ( ! $Request instanceof Request) {
            $Request = CtxRequest::getInstance()->request;
            if (empty($Request)) {
                return false;
            }
        }

        // 优先 X-Real-IP：nginx 用 proxy_set_header X-Real-IP $remote_addr 覆盖，是单一可信值
        $realIp = trim($Request->getHeaderLine('x-real-ip'));
        if ($realIp !== '' && strcasecmp($realIp, 'unknown') !== 0) {
            return $realIp;
        }

        // 值为空或 unknown 视为无效头，继续回落到下一来源

        // X-Forwarded-For 在代理链多时可能有多段，且若配置成 $proxy_add_x_forwarded_for，最左段是客户端可伪造的
        $xff = trim($Request->getHeaderLine('x-forwarded-for'));
        if ($xff !== '') {
            $ipArr = explode(',', $xff);
            $candidate = trim(array_pop($ipArr));
            if ($candidate !== '' && strcasecmp($candidate, 'unknown') !== 0) {
                return $candidate;
            }
        }

        return false;
    }
}


if ( ! function_exists('lang')) {
    function lang($const = '')
    {
        return I18N::getInstance()->translate($const);
    }
}

if ( ! function_exists('notice')) {
    function notice($content = '', $title = null, $name = 'default')
    {
        // 富文本
        if ($title) {
            config('ES_NOTIFY.driver') == 'feishu' ? feishu_textarea($title, $content, true, $name) : dingtalk_markdown($title, $content, true, $name);
        } else {
            config('ES_NOTIFY.driver') == 'feishu' ? feishu_text($content, true, $name) : dingtalk_text($content, true, $name);
        }
    }
}

if ( ! function_exists('notice_async')) {
    /**
     * 异步发送告警：HTTP worker 的请求协程里投递到 Task 进程发送，其余场景（CLI、定时任务、Task 进程）直接发送
     * 原因：notice 底层 hcurl 无超时且默认重试 3 次，在请求协程里同步外呼飞书，对端一慢会把业务协程一起拖住
     * 是否为 HTTP worker 由 ServerTuning::onWorkerStart 标记，未注册 ServerTuning 的项目始终同步发送，行为与 notice() 一致
     * @param string $content
     * @param string|null $title 有值则按富文本发送
     * @param string $name
     */
    function notice_async($content = '', $title = null, $name = 'default')
    {
        if (Coroutine::getCid() < 0 || ! ServerTuning::isHttpWorker()) {
            notice($content, $title, $name);
            return;
        }

        try {
            $ret = TaskManager::getInstance()->async(new NoticeTask([
                'content' => $content,
                'title' => $title,
                'name' => $name,
            ]));
            if ($ret === Task::PUSH_IN_QUEUE) {
                return;
            }
            // 投递失败（Task 进程没起来、队列满了）不能把告警丢了，退回同步发送
            trace("notice_async 投递失败[{$ret}]，改为同步发送：$content", 'error');
        } catch (\Throwable $e) {
            trace("notice_async 投递异常：{$e->getMessage()}，改为同步发送：$content", 'error');
        }
        notice($content, $title, $name);
    }
}

if ( ! function_exists('notice_limit')) {
    /**
     * 限频 + 异步告警：同一 $key 在本进程内 $interval 秒内只发一条，期间被省略的条数附在下一条里
     * 与 trace_limit() 对应，用于依赖不可用这类会连续失败的告警（如云商驱动失败、内网接口不通），避免每个请求都推一次飞书
     * @param string $key 限频标识
     * @param string $content
     * @param string|null $title 有值则按富文本发送
     * @param string $name 告警群
     * @param int|null $interval 秒，不传取 ES_NOTIFY.interval（未配置为 60），0 为不限频
     */
    function notice_limit(string $key, $content = '', $title = null, $name = 'default', ?int $interval = null)
    {
        static $last = [], $suppressed = [];
        $interval = $interval ?? intval(config('ES_NOTIFY.interval') ?? 60);
        $now = time();
        if ($interval > 0 && isset($last[$key]) && $now - $last[$key] < $interval) {
            $suppressed[$key] = ($suppressed[$key] ?? 0) + 1;
            return;
        }
        $last[$key] = $now;
        if ( ! empty($suppressed[$key])) {
            $content .= "\n（上次告警后同类告警另有 {$suppressed[$key]} 条已省略）";
            $suppressed[$key] = 0;
        }
        notice_async($content, $title, $name);
    }
}

if ( ! function_exists('wechat_notice')) {
    function wechat_notice($content = '', $name = 'default')
    {
        EsNotify::getInstance()->doesOne('weChat', new Notice([
            'templateId' => config("ES_NOTIFY.weChat.$name.tplId.notice"),
            'content' => $content,
        ]), $name);
    }
}


if ( ! function_exists('wechat_warning')) {
    function wechat_warning($content = '', $name = 'default')
    {
        EsNotify::getInstance()->doesOne('weChat', new Notice([
            'templateId' => config("ES_NOTIFY.weChat.$name.tplId.warning"),
            'content' => $content,
        ]), $name);
    }
}


if ( ! function_exists('dingtalk_text')) {
    function dingtalk_text($content = '', $at = true, $name = 'default')
    {
        EsNotify::getInstance()->doesOne('dingTalk', new Text([
            'content' => $content,
            'isAtAll' => $at
        ]), $name);
    }
}


if ( ! function_exists('dingtalk_markdown')) {
    function dingtalk_markdown($title = '', $text = '', $at = true, $name = 'default')
    {
        if (is_array($text)) {
            $arr = ['### **' . $title . '**'];
            foreach ($text as $key => $value) {
                $exp = strpos(strtolower($key), 'exp') === 0;
                $arr[] = $exp ? $value : "- $key: $value";
            }
            $text = implode(" \n\n ", $arr);
        }
        EsNotify::getInstance()->doesOne('dingTalk', new Markdown([
            'title' => $title,
            'text' => $text,
            'isAtAll' => $at
        ]), $name);
    }
}


if ( ! function_exists('feishu_text')) {
    function feishu_text($content = '', $at = true, $name = 'default')
    {
        EsNotify::getInstance()->doesOne('feishu', new FeishuText([
            'content' => $content,
            'isAtAll' => $at
        ]), $name);
    }
}


if ( ! function_exists('feishu_textarea')) {
    function feishu_textarea($title = '', $content = '', $at = true, $name = 'default')
    {
        EsNotify::getInstance()->doesOne('feishu', new Textarea(array_merge([
            'content' => $content,
            'isAtAll' => $at
        ], $title && is_string($title) ? ['title' => $title] : [])), $name);
    }
}


if ( ! function_exists('feishu_card')) {
    function feishu_card($title = '', $content = '', $at = true, $name = 'default')
    {
        EsNotify::getInstance()->doesOne('feishu', new Card(array_merge([
            'content' => $content,
            'isAtAll' => $at
        ], $title && is_string($title) ? ['title' => $title] : [])), $name);
    }
}


if ( ! function_exists('array_to_std')) {
    function array_to_std(array $array = [])
    {
        $func = __FUNCTION__;
        $std = new \stdClass();
        foreach ($array as $key => $value) {
            $std->{$key} = is_array($value) ? $func($value) : $value;
        }
        return $std;
    }
}


if ( ! function_exists('geo')) {
    /**
     * 将IP解析为地区数据
     * @install composer require czdb/searcher
     * @github https://github.com/tagphi/czdb_searcher_php
     * @website https://cz88.net/
     * @param string $ip
     * @param int|string $num
     *                      all：返回整个ip解析地址，数组格式
     *                      isp：返回包含网络供应商的数组
     *                      数字：返回ip解析地址中的指定索引成员
     * DbSearcher 按库文件做进程级单例，不再每次都打开文件、解密文件头（实测 1.33ms → 0.02ms）
     *  - 查询过程是 fseek + fread，未开启文件 Hook 时不会切换协程，单例在协程间共享是安全的；开启了文件 Hook 则退回每次新建
     *  - 构造失败（文件缺失、授权过期）时 60 秒内不再重试，错误日志限频
     *  - 每 5 分钟检查一次库文件修改时间，更新库文件后自动重新打开
     * @return string|array
     */
    function geo($ip = '', $num = 'all')
    {
        static $searchers = [], $failAt = [], $checkAt = [], $mtimes = [];

        /**
         * db_file_ipv4: ipv4文件路径
         * db_file_ipv6: ipv6文件路径
         * key：密钥
         * query_type（可选）: BTREE(默认) | MEMORY,查询模式，见DbSearcher类常量
         *
         */
        if ( ! $config = config('CZ88')) {
            trace_limit('geo_config_empty', 'geo函数 config empty', 'error');
            return is_numeric($num) ? '' : [];
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $dbFile = $config['db_file_ipv6'];
        } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $dbFile = $config['db_file_ipv4'];
        } else {
            trace_limit('geo_ip_invalid', "ip invalid: $ip", 'error');
            return is_numeric($num) ? '' : [];
        }

        $queryType = $config['query_type'] ?? DbSearcher::QUERY_TYPE_BTREE;
        $now = time();
        $shared = ! (class_exists(Runtime::class) && (Runtime::getHookFlags() & SWOOLE_HOOK_FILE));
        $dbSearcher = null;
        try {
            if ( ! $shared) {
                $dbSearcher = new DbSearcher($dbFile, $queryType, $config['key']);
            } else {
                // 库文件更新后重新打开
                if (isset($searchers[$dbFile]) && $now - ($checkAt[$dbFile] ?? 0) >= 300) {
                    $checkAt[$dbFile] = $now;
                    clearstatcache(true, $dbFile);
                    if (@filemtime($dbFile) !== $mtimes[$dbFile]) {
                        $searchers[$dbFile]->close();
                        unset($searchers[$dbFile]);
                    }
                }
                if ( ! isset($searchers[$dbFile])) {
                    if (isset($failAt[$dbFile]) && $now - $failAt[$dbFile] < 60) {
                        return is_numeric($num) ? '' : [];
                    }
                    try {
                        $mtimes[$dbFile] = @filemtime($dbFile);
                        $searchers[$dbFile] = new DbSearcher($dbFile, $queryType, $config['key']);
                        $checkAt[$dbFile] = $now;
                        unset($failAt[$dbFile]);
                    } catch (\Throwable $e) {
                        $failAt[$dbFile] = $now;
                        throw $e;
                    }
                }
                $dbSearcher = $searchers[$dbFile];
            }

            $region = $dbSearcher->search($ip);
            $shared or $dbSearcher->close();

            // 注意分隔符一定要用–，最好是复制粘贴，以防写错！！！

            // ip解析示例：
            // ["美国–新泽西州–伯灵顿", "Comcast有线通信股份有限公司"]
            // ["中国–广东–深圳", "电信"]
            // ["中国–台湾", "中华电信]
            // ["中国–香港", "城市电讯有限公司"]
            // ["中国–澳门", "澳门电讯"]

            $arr = explode("\t", $region);
            // 业务需求，港澳台跟大陆一样保持在第一级
            $str = str_replace(['中国–台湾', '中国–香港', '中国–澳门', '中国–'], ['中国台湾–台湾', '中国香港–香港', '中国澳门–澳门', '中国' . config('INLAND') . '–'], $arr[0]);

            // 支持返回isp网络供应商,注意必须全等，0 == 'isp' 结果为true
            if ($num === 'isp') {
                $arr[0] = $str;
                return $arr;
            }

            $arr = explode('–', $str);

            return is_numeric($num) ? $arr[$num] : $arr;
        } catch (\Throwable $e) {
            $shared or ($dbSearcher && $dbSearcher->close());
            trace_limit("geo_error_$dbFile", "geo: $ip error:" . $e->getMessage(), 'error');
            return is_numeric($num) ? '' : [];
        }
    }
}

if ( ! function_exists('ip_region')) {
    /**
     * 获取IP所属地区文本，基于 geo() 查询，失败或非法IP返回空字符串
     * @param string $ip
     * @return string 如 "中国 广东 深圳"
     */
    function ip_region($ip = '')
    {
        if ( ! is_string($ip) || $ip === '' || ! function_exists('geo')) {
            return '';
        }
        $area = geo($ip);
        return is_array($area) ? implode(' ', array_filter($area)) : '';
    }
}


if ( ! function_exists('sysinfo')) {
    /**
     * 获取系统设置的动态配置
     * 优先读当前模块的 Sysinfo 模型（如 Sdk\Sysinfo），没有则读 Admin\Sysinfo
     * 进程内缓存 5 秒（见 LocalCache）：同一 worker 的协程共享，避免每次调用都走 Redis GET + unserialize；
     * 代价是后台改变量后最多 5 秒生效，回源失败时继续用旧值
     * @document http://www.easyswoole.com/Components/Spl/splArray.html
     * @param string|true|null $key true-直接返回SplArray对象，非true取值与 SplArray->get 相同
     * @param string|null $default 默认值
     * @return array|SplArray|mixed|null
     */
    function sysinfo($key = null, $default = null)
    {
        $spl = LocalCache::remember('sysinfo', 5, function () {
            $name = ucfirst(APP_MODULE) . '\\Sysinfo';
            find_model($name, false) or $name = 'Admin\\Sysinfo';
            /** @var \App\Model\Admin\Sysinfo $model */
            $model = model($name);
            return $model->cacheSpl(true);
        });
        return $key === true ? $spl : $spl->get($key, $default);
    }
}


if ( ! function_exists('array_merge_decode')) {
    /**
     * array_merge_decode
     * @param array $array
     * @param array $merge
     * @return array
     */
    function array_merge_decode($array, $merge = [])
    {
        foreach (['array', 'merge'] as $var) {
            if (is_string($$var) && ($decode = json_decode($$var, true))) {
                $$var = $decode;
            }
        }
        return array_merge_multi($merge, $array);
    }
}


if ( ! function_exists('get_mode')) {
    /**
     * 获取当前运行环境
     * @param string $type all:返回整个模式值; mode:返回模块值; env:返回环境值
     * @return string 环境|模块.环境
     */
    function get_mode($type = 'env')
    {
        // dev|test|produce|user.test|sdk.dev|...
        $runMode = Core::getInstance()->runMode();
        if ($type === 'all') {
            return $runMode;
        }
        $runMode = explode('.', $runMode);
        return $type === 'mode' ? $runMode[0] : ($runMode[1] ?? $runMode[0]);
    }
}


if ( ! function_exists('is_env')) {
    /**
     * 判断当前运行环境
     * @param string|array $env dev|test|produce|user.test|sdk.dev|...
     * @return bool
     */
    function is_env($env = 'dev')
    {
        $_env = get_mode();
        return is_array($env) ? in_array($_env, $env) : $_env === $env;
    }
}


if ( ! function_exists('is_module')) {
    /**
     * @param string|array $name log|sdk|pay|user|admin|account|....
     * @return bool
     */
    function is_module($name = 'log')
    {
        $_mode = get_mode('mode');
        return is_array($name) ? in_array($_mode, $name) : $_mode === $name;
    }
}


if ( ! function_exists('memory_convert')) {
    /**
     * 转换内存单位
     * @param numeric $bytes
     * @return string
     */
    function memory_convert($bytes)
    {
        $s = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $e = floor(log($bytes) / log(1024));

        return sprintf('%.2f ' . $s[$e], ($bytes / pow(1024, floor($e))));
    }
}


if ( ! function_exists('json_decode_ext')) {
    /**
     * json_decode的加强版，自动将extension字段处理为数组类型
     * @param string $data
     * @return array|mixed|string
     */
    function json_decode_ext($data = '')
    {
        is_string($data) && ($json = json_decode($data, true)) && $data = $json;

        is_array($data) && isset($data['extension']) && ! is_array($data['extension']) && ($data['extension'] = json_decode($data['extension'], true));
        return $data;
    }
}


if ( ! function_exists('get_google_service_account')) {

    /**
     * Google服务账号文件路径
     * @param string $pkgbnd
     * @return string
     */
    function get_google_service_account($pkgbnd)
    {
        return EASYSWOOLE_ROOT . "/../utility/google-service-account_$pkgbnd.json";
    }
}


if ( ! function_exists('http_tracker')) {
    /**
     * 子链路记录，返回一个结束回调，必须保证结束回调被调用
     * @param string $pointName 标识名
     * @param array $data 除自定义参数外，这些key尽量传递完整：ip,method,path,url,GET,POST,JSON,server_name,header
     * @param string|null $parentId 父级的pointId(在go函数内才需要传)
     * @return Closure
     */
    function http_tracker(string $pointName, array $data = [], $parentId = null)
    {
        // TODO 代码可能有冗余，待优化
        // 兼容go函数内的场景
        if ( ! is_null($parentId)) {
            $point = HttpTracker::getInstance()->createStart($pointName);
            $parentId && $point->setParentId($parentId);
            $point && $point->setStartArg($data + ['server_name' => config('SERVNAME')]);

            return function ($data = [], int $httpCode = 200) use ($point) {
                if ($point) {
                    $point->setEndArg(['httpStatusCode' => $httpCode, 'data' => $data])->end();
                }
            };
        }

        $point = HttpTracker::getInstance()->startPoint();
        $childPoint = false;
        if ($point) {
            $childPoint = $point->appendChild($pointName)->setStartArg($data + ['server_name' => config('SERVNAME')]);
        }

        return function ($data = [], int $httpCode = 200) use ($point, $childPoint) {
            if ($point && $childPoint) {
                $childPoint->setEndArg(['httpStatusCode' => $httpCode, 'data' => $data])->end();
            }
        };
    }
}


if ( ! function_exists('format_keyval')) {
    function format_keyval($kv = [])
    {
        $data = [];
        foreach ($kv as $arr) {
            if (empty($arr['Key']) || empty($arr['Value'])) {
                continue;
            }
            $data[$arr['Key']] = $arr['Value'];
        }
        return $data;
    }
}


if ( ! function_exists('unformat_keyval')) {
    function unformat_keyval($kv = [])
    {
        $result = [];
        foreach ($kv as $key => $value) {
            $result[] = [
                'Key' => $key,
                'Value' => $value
            ];
        }
        return $result;
    }
}


if ( ! function_exists('sign')) {
    /**
     * 简单的签名与验签
     * @param string|array $data 要参与签名的数据
     * @param string|null $sign 有传值则表示要验签
     * @param string $key 指定密钥，空则取 config('ENCRYPT.apikey')
     * @return string|bool  返回签名或验签结果
     */
    function sign($data, $sign = null, $key = '')
    {
        $key = $key ?: config('ENCRYPT.apikey');
        if ( ! $key) {
            throw new \Exception('Missing configuration: ENCRYPT.apikey');
        }

        if (is_array($data)) {
            ksort($data);
            $data = json_encode($data);
        }
        $hash = md5($data . $key);
        return is_null($sign) ? $hash : $hash === $sign;
    }
}


if ( ! function_exists('lan_sign')) {
    /**
     * 内网 API 的 md5 签名（request_lan_api、Crontab\Driver\Http 发请求时用）
     * 按传输后的样子签名：先 http_build_query 再 parse_str，值全部转成字符串、null 去掉，
     * 这样服务端不论收到的是 GET、表单还是 JSON，用 lan_sign_verify 都能对上
     * @param array $params 要发出去的参数，不含 sign
     * @param string $key 指定密钥，空则取 config('ENCRYPT.apikey')
     * @return string
     */
    function lan_sign(array $params, $key = ''): string
    {
        parse_str(http_build_query($params), $norm);
        return sign($norm, null, $key);
    }
}

if ( ! function_exists('lan_sign_nonce_pool')) {
    /**
     * nonce 校验使用的 Redis 池名：优先 LAN_API.nonce_pool 配置，其次当前模块自己的池（APP_MODULE），
     * 最后取 config('REDIS') 的第一个池。池不存在时返回空串，调用方跳过 nonce 校验
     * @return string
     */
    function lan_sign_nonce_pool(): string
    {
        $name = config('LAN_API.nonce_pool');
        if (is_string($name) && $name !== '') {
            return $name;
        }
        $pools = config('REDIS');
        if ( ! is_array($pools) || empty($pools)) {
            return '';
        }
        if (defined('APP_MODULE') && isset($pools[APP_MODULE])) {
            return APP_MODULE;
        }
        $keys = array_keys($pools);
        return (string)reset($keys);
    }
}

if ( ! function_exists('lan_sign_verify')) {
    /**
     * 内网 API 的 md5 验签，与 lan_sign 配对
     * @param array|null $params 调用方传来的原始参数（含 sign），不传则取当前请求的 request_raw_params()
     * @param string $key 指定密钥，空则取 config('ENCRYPT.apikey')
     * @return bool
     */
    function lan_sign_verify(?array $params = null, $key = ''): bool
    {
        // 不用控制器的 $this->input：可能已被 httpOnRequestFunc 改写过，见 request_raw_params
        $params = $params ?? request_raw_params();
        $sign = $params['sign'] ?? '';
        // sign 本身不参与签名
        unset($params['sign']);
        if ( ! is_string($sign) || $sign === '') {
            return false;
        }
        // 时间戳校验，防重放：只认 300 秒内的签名
        // 新协议用 _time，避免覆盖业务参数里的 time；旧协议和旧 md5 规则仍然只看 time
        $time = $params['_time'] ?? $params['time'] ?? null;
        if ( ! is_numeric($time) || abs(time() - (int)$time) > 300) {
            return false;
        }
        $key = $key ?: config('ENCRYPT.apikey');
        if ( ! $key) {
            throw new \Exception('Missing configuration: ENCRYPT.apikey');
        }
        $signOk = hash_equals(lan_sign($params, $key), $sign);
        if ( ! $signOk) {
            // 兼容旧规则 md5(encry . time . apikey)，供尚未升级的调用方过渡
            $encry = $params['encry'] ?? '';
            $legacyTime = $params['time'] ?? '';
            $legacy = md5(
                (is_scalar($encry) ? (string)$encry : '')
                . (is_scalar($legacyTime) ? (string)$legacyTime : '')
                . $key
            );
            $signOk = hash_equals($legacy, $sign);
        }
        if ( ! $signOk) {
            return false;
        }
        // 带 nonce 的请求只允许使用一次；Redis 不可用时退回时间戳校验，不阻断业务
        $nonce = $params['nonce'] ?? '';
        if (is_string($nonce) && $nonce !== '') {
            try {
                $poolName = lan_sign_nonce_pool();
                if ($poolName !== '') {
                    $passed = RedisPool::invoke(function (Redis $redis) use ($nonce) {
                        return (bool)$redis->set('lan_sign_nonce:' . md5($nonce), 1, ['NX', 'EX' => 600]);
                    }, $poolName);
                    // 池未注册时 invoke 返回 null，只有明确返回 false 才视为重复 nonce
                    if ($passed === false) {
                        return false;
                    }
                }
            } catch (\Throwable $e) {
                // ignore
            }
        }
        return true;
    }
}


if ( ! function_exists('request_raw_params')) {
    /**
     * 调用方实际传来的参数（GET + 表单或 JSON），合并规则与 BaseControllerTrait::requestParams 相同
     * 验签不能用控制器的 $this->input：各项目可能在 httpOnRequestFunc 里改写 Request 的参数
     * （如 LamUnit::utilityParam 会强制写入 ip、补 versioncode），这里读 Swoole 原始请求，不受这些改写影响
     * @param Request|null $request 空则取当前协程的请求
     * @return array 不在 HTTP 请求里时返回空数组
     */
    function request_raw_params(?Request $request = null): array
    {
        $request = $request ?: CtxRequest::getInstance()->request;
        $swoole = $request ? $request->getSwooleRequest() : null;
        if ( ! $swoole) {
            return [];
        }
        $post = $swoole->post;
        if (empty($post) && ($raw = $swoole->rawContent())) {
            $post = json_decode($raw, true);
        }
        return array_merge($swoole->get ?: [], is_array($post) ? $post : []);
    }
}


if ( ! function_exists('report_redis_key')) {
    /**
     * 返回上报队列里的redis-key
     * @param string $key 具体动作 或 归类.具体动作
     * @param string $type 归类
     * @param string $sys 系统
     * @return string
     */
    function report_redis_key($key = '', $type = 'origin', $sys = 'log')
    {
        $k = strpos($key, '.') ? explode('.', $key) : [$type, $key];
        return config("QUEUE.$sys.$k[0].$k[1]")
            // 定义啥就是啥
            ?// 例如： Report:Origin-Active
            : (config("QUEUE.$sys.prefix") . ucfirst($k[0]) . '-' . ucfirst($k[1]));
    }
}


if ( ! function_exists('redis_list_push')) {
    /**
     * 入redis队列
     * @param Redis $redis
     * @param string $key
     * @param mixed $data
     * @param bool $left 是否lpush，默认为rpush
     * @return false|int|Redis
     */
    function redis_list_push(Redis $redis, string $key, $data, bool $left = false)
    {
        if ( ! is_scalar($data)) {
            $data = json_encode($data);
        }
        $clusterNumber = config('QUEUE.clusterNumber');
        $clusterNumberWrite = config('QUEUE.clusterNumberWrite');
        // 写一定要比读小！！！不然redis会爆！！！
        $cn = min($clusterNumber ?: 0, $clusterNumberWrite ?: 0);
        if ($cn > 0) {
            mt_srand();
            // 在 $key、$key.1 ～ $key.N 这 N+1 个分片里均匀随机，不写 $key.0
            // 原来是 mt_rand(-1, $cn)：-1 和 0 都落到 $key，$key 拿到的写入量是其他分片的 2 倍
            $index = mt_rand(0, $cn);
            $index > 0 && $key .= ".$index";
        }

        return $left ? $redis->lPush($key, $data) : $redis->rPush($key, $data);
    }
}


if ( ! function_exists('redis_list_keys')) {
    /**
     * redis队列的全部分片key，与 redis_list_push 配对：push 随机写入其中一个，读取时要遍历全部
     * 不含 $key.0：redis_list_push 从来不写它，原来每轮出队都对它白白 LPOP 一次
     * @param string $key
     * @return array [$key, "$key.1", ..., "$key.N"]
     */
    function redis_list_keys(string $key): array
    {
        // 读一定要比写大！！！不然redis会爆！！！
        $cn = max(config('QUEUE.clusterNumber') ?: 0, config('QUEUE.clusterNumberWrite') ?: 0);
        $list = [$key];
        if ($cn > 0) {
            for ($i = 1; $i <= $cn; ++$i) {
                $list[] = "$key.$i";
            }
        }
        return $list;
    }
}


if ( ! function_exists('repeat_array_keys')) {
    /**
     * 数组中指定的几个key脱敏处理
     * @param array $data
     * @param array $keys
     * @param int $len
     * @return array
     */
    function repeat_array_keys($data, array $keys = [], int $len = 10): array
    {
        if ( ! is_array($data) || empty($keys)) {
            return $data;
        }

        foreach ($data as $key => &$val) {
            if (in_array($key, $keys)) {

                $prefix = substr($val, 0, $len);
                $suffix = substr($val, 0 - $len);

                $val = "$prefix***********$suffix";
            }
        }

        return $data;
    }
}

/******************** 一些请求内网api的封装 *********************/

if ( ! function_exists('request_admin_api')) {
    /**
     * 请求后台API
     * @param string $uri 地址
     * @param array $data 参数
     * @param string $method 请求方式
     * @param string $encry 加密方式  rsa或md5之类的
     * @param array $headers 头信息
     * @param string $notice 通知的主体（飞书|钉钉|……）标识
     * @param array $cfg 其它配置值，最终会传给 HttpRequest::request内使用
     * @return array|bool
     */
    function request_admin_api($uri, $data = [], $method = 'GET', $encry = 'rsa', $headers = [], $notice = 'default', $cfg = [])
    {
        // 如果有其它逻辑处理，可在此单独写。甚至可在APP级别重写本函数
        // .....

        return request_lan_api('admin', $uri, $data, $method, $encry, $headers, $notice, $cfg);
    }
}

if ( ! function_exists('request_sdk_api')) {
    /**
     * 请求SDK API
     * @param string $uri 地址
     * @param array $data 参数
     * @param string $method 请求方式
     * @param string $encry 加密方式  rsa或md5之类的
     * @param array $headers 头信息
     * @param string $notice 通知的主体（飞书|钉钉|……）标识
     * @param array $cfg 其它配置值，最终会传给 HttpRequest::request内使用
     * @return array|bool
     */
    function request_sdk_api($uri, $data = [], $method = 'GET', $encry = 'md5', $headers = [], $notice = 'default', $cfg = [])
    {
        // 如果有其它逻辑处理，可在此单独写。甚至可在APP级别重写本函数
        // .....

        return request_lan_api('sdk', $uri, $data, $method, $encry, $headers, $notice, $cfg);
    }
}

if ( ! function_exists('request_log_api')) {
    /**
     * 请求LOG API
     * @param string $uri 地址
     * @param array $data 参数
     * @param string $method 请求方式
     * @param string $encry 加密方式  rsa或md5之类的
     * @param array $headers 头信息
     * @param string $notice 通知的主体（飞书|钉钉|……）标识
     * @param array $cfg 其它配置值，最终会传给 HttpRequest::request内使用
     * @return array|bool
     */
    function request_log_api($uri, $data = [], $method = 'GET', $encry = 'md5', $headers = [], $notice = 'default', $cfg = [])
    {
        // 如果有其它逻辑处理，可在此单独写。甚至可在APP级别重写本函数
        // .....

        return request_lan_api('log', $uri, $data, $method, $encry, $headers, $notice, $cfg);
    }
}

if ( ! function_exists('request_pay_api')) {
    /**
     * 请求PAY API
     * @param string $uri 地址
     * @param array $data 参数
     * @param string $method 请求方式
     * @param string $encry 加密方式  rsa或md5之类的
     * @param array $headers 头信息
     * @param string $notice 通知的主体（飞书|钉钉|……）标识
     * @param array $cfg 其它配置值，最终会传给 HttpRequest::request内使用
     * @return array|bool
     */
    function request_pay_api($uri, $data = [], $method = 'GET', $encry = 'md5', $headers = [], $notice = 'default', $cfg = [])
    {
        // 如果有其它逻辑处理，可在此单独写。甚至可在APP级别重写本函数
        // .....

        return request_lan_api('pay', $uri, $data, $method, $encry, $headers, $notice, $cfg);
    }
}


if ( ! function_exists('request_lan_api')) {
    /**
     * 请求内网api
     * $cfg 除透传给 HttpRequest 外，还支持：
     *  - timeout：超时秒数，不传取 LAN_API.timeout，都没有则不设超时（hcurl 默认不设超时，对端不响应时请求协程会一直挂住）
     *  - breaker：熔断标识。同一标识连续失败后一段时间内直接返回 false（不发请求），用于可降级的热路径，见 Breaker
     * 热路径建议：['timeout' => 1, 'retryTimes' => 0, 'throw' => false, 'breaker' => 'xxx']，失败时调用方自行降级
     * 失败告警走 notice_limit（限频 + 异步）
     * @param string $lan_key admin|sdk|pay|log
     * @param string $uri 地址
     * @param array $data 参数
     * @param string $method 请求方式
     * @param string $encry 加密方式  rsa或md5之类的
     * @param array $headers 头信息
     * @param string $notice 通知的主体（飞书|钉钉|……）标识
     * @param array $cfg 其它配置值，最终会传给 HttpRequest::request内使用
     * @return array|bool
     */
    function request_lan_api($lan_key, $uri, $data = [], $method = 'GET', $encry = 'md5', $headers = [], $notice = 'default', $cfg = [])
    {
        $method = strtoupper($method);
        /**
         * 配置的结构可参考如下： ip为服务器的内网IP（建议填固定的服务器，不受减服影响的那种），多组可实现类似负载的效果
         * {
         * "produce": {
         * // 1. array：多个ip或域名，随机抽一个请求
         * // 2. string: 直接请求
         * // 3. 协议可带可不带，不带则默认http
         * "ip": [
         * "172.16.32.16",
         * "172.16.32.17"
         * ],
         * "domain": "inland-pay.xxx.xxx"
         * },
         * "test": {
         * "ip": 'https://xxxx.xxx',
         * "domain": "test-inland-pay.xxx.xxx"
         * }
         * }
         */
        $lan = sysinfo($lan_key . '_lan');
        $lan = $lan[get_mode()] ?? config(strtoupper($lan_key . '_lan'));
        if ( ! $lan) {
            notice_limit("lan_api_cfg_$lan_key", "{$lan_key} API请求失败，config或sysinfo未配置{$lan_key}_lan");
            return false;
        }

        $breaker = $cfg['breaker'] ?? '';
        if ($breaker && ! Breaker::allow($breaker)) {
            return false;
        }

        // 参数加密：每次发送/重试都重新生成 _time/nonce/sign，避免重试复用 nonce 被当成重放
        // 协议字段用 _time，不覆盖业务参数里可能存在的 time
        $encryLower = strtolower($encry);
        if ( ! in_array($encryLower, ['rsa', 'md5'], true)) {
            notice_limit("lan_api_encry_$lan_key", "{$lan_key} API请求失败，未知的加密协议$encry");
            return false;
        }
        $buildParams = function () use ($encryLower, $data) {
            switch ($encryLower) {
                case 'rsa':
                    // 明文里带签名、时间戳和随机串，接收方解密后必须校验，防止只用公钥加密伪造报文
                    $openssl = LamOpenssl::getInstance();
                    $payload = $data;
                    $payload['encry'] = 'rsa';
                    $payload['_time'] = time();
                    $payload['nonce'] = bin2hex(random_bytes(16));
                    $payload['sign'] = lan_sign($payload);
                    return [
                        'encry' => 'rsa',
                        config('RSA.key') => $openssl->encrypt(json_encode($payload))
                    ];

                // 注意这种方式为了安全，记得在服务提供方的代码里写验签
                default:
                    $params = $data;
                    $params['encry'] = 'md5';
                    $params['_time'] = time();
                    $params['nonce'] = bin2hex(random_bytes(16));
                    // 验签见 lan_sign_verify
                    $params['sign'] = lan_sign($params);
                    return $params;
            }
        };

        // 支持字符串和数组配置
        $lanIp = is_array($lan['ip']) ? ($lan['ip'][array_rand($lan['ip'])]) : $lan['ip'];
        // 支持带协议
        $url = is_http_protocol($lanIp) ? $lanIp : "http://{$lanIp}{$uri}";

        $timeout = $cfg['timeout'] ?? config('LAN_API.timeout') ?? 0;
        unset($cfg['timeout'], $cfg['breaker']);
        $option = $timeout > 0 ? ['client_set' => ['timeout' => floatval($timeout)]] : [];

        // 重试由本函数控制（HttpRequest 内部重试会复用同一份 nonce/sign）
        $retryTimes = max(0, intval($cfg['retryTimes'] ?? 3));
        $retrySeconds = floatval($cfg['seconds'] ?? 0.5);
        $throw = $cfg['throw'] ?? true;
        $cfg = array_merge($cfg, [
            'keyword' => $lan_key,
            'retryTimes' => 0,
            'retryCallback' => function () {
                return true;
            }
        ]);

        try {
            $res = null;
            for ($attempt = 0; $attempt <= $retryTimes; $attempt++) {
                if ($attempt > 0) {
                    Coroutine::sleep($retrySeconds);
                }
                $params = $buildParams();
                $res = hcurl($url, $params, $method, ['Host' => $lan['domain']] + $headers, $cfg, $option);
                if (is_array($res) && ($res['code'] ?? 0) == 200) {
                    $breaker && Breaker::success($breaker);
                    return $res['result'];
                }
            }
            if (is_array($res)) {
                // 对端有正常的业务响应（只是业务码不是 200）说明服务是通的，不计入熔断；只有超时、断线、非 JSON 才算失败
                if ($throw) {
                    throw new \Exception(json_encode($res, JSON_UNESCAPED_UNICODE), intval($res['code'] ?? 0));
                }
                $breaker && Breaker::success($breaker);
                return $res['result'] ?? null;
            }
            $breaker && Breaker::fail($breaker);
            return null;
        } catch (\Exception $e) {
            $breaker && Breaker::fail($breaker);
            notice_limit("lan_api_$lan_key$uri", $e->getMessage(), null, $notice);
            if ($cfg['throw'] ?? true) {
                throw $e;
            } else {
                return false;
            }
        }
    }
}


/******************** 云组件助手函数的封装 *********************/

if ( ! function_exists('get_drivers')) {
    /**
     * 主函数，获取实例
     * @param string $clsname 组件类名
     * @param string $cfgname 配置的名称
     * @param $config
     * @return mixed
     * @throws Exception
     */
    function get_drivers($clsname = '', $cfgname = '', $config = [])
    {
        $clsname = ucfirst($clsname);
        $cfg = config($cfgname);
        $driver = ucfirst(is_array($cfg['driver']) ? $config['driver'] : $cfg['driver']);

        $cfg = $cfg[$driver] ?? $cfg['config'];
        $className = "\\WonderGame\\EsUtility\\Common\\CloudLib\\$clsname\\$driver";
        if ( ! class_exists($className)) {
            throw new \Exception("$clsname Driver Not Found");
        }
        return new $className(array_merge($cfg, $config));
    }
}


if ( ! function_exists('cdn')) {
    /**
     * 助手函数，返回cdn操作对象
     * @param array $config
     * @return CdnInterface
     * @throws Exception
     */
    function cdn($config = []): CdnInterface
    {
        return get_drivers(__FUNCTION__, 'CDN_CLOUD', $config);
    }
}


if ( ! function_exists('storage')) {
    /**
     * 助手函数，返回storage操作对象
     * @param array $config
     * @return StorageInterface
     * @throws Exception
     */
    function storage($config = []): StorageInterface
    {
        return get_drivers(__FUNCTION__, strtoupper(__FUNCTION__), $config);
    }
}

if ( ! function_exists('captcha')) {
    /**
     * 助手函数，返回captcha操作对象
     * @param array $config
     * @return CaptchaInterface
     * @throws Exception
     */
    function captcha($config = []): CaptchaInterface
    {
        return get_drivers(__FUNCTION__, strtoupper(__FUNCTION__), $config);
    }
}


if ( ! function_exists('dns')) {
    /**
     * 助手函数，返回dns操作对象
     * @param array $config
     * @return DnsInterface
     * @throws Exception
     */
    function dns($config = []): DnsInterface
    {
        return get_drivers(__FUNCTION__, strtoupper(__FUNCTION__), $config);
    }
}


if ( ! function_exists('email')) {
    /**
     * 助手函数，返回email操作对象
     * @param array $config
     * @return EmailInterface
     * @throws Exception
     */
    function email($config = []): EmailInterface
    {
        return get_drivers(__FUNCTION__, strtoupper(__FUNCTION__), $config);
    }
}


if ( ! function_exists('sms')) {
    /**
     * 助手函数，返回sms操作对象
     * @param array $config
     * @return SmsInterface
     * @throws Exception
     */
    function sms($config = []): SmsInterface
    {
        return get_drivers(__FUNCTION__, strtoupper(__FUNCTION__), $config);
    }
}

/******************** 媒体或渠道常用函数的封装 *********************/

if ( ! function_exists('get_media_byauth')) {
    /**
     * 根据权限值获取媒体ids
     * @param int $auth 权限值
     * @return array
     */
    function get_media_byauth(int $auth = 0)
    {
        $medias = array_filter(config('MEDIA'), function ($arr) use ($auth) {
            return in_array($auth, $arr['auth'] ?? []);
        });
        return array_column($medias ?: [], 'id');
    }
}


if ( ! function_exists('get_media_byid')) {
    /**
     * 根据媒体id获取媒体信息
     * @param int $id 媒体id
     * @param string $field 仅返回指定字段
     * @return array|string
     */
    function get_media_byid(int $id = 0, string $field = '')
    {
        $media = array_column(config('MEDIA'), null, 'id');
        if (empty($media[$id]['extend'])) {
            return ! empty($field) ? ($media[$id][$field] ?? '') : ($media[$id] ?? '');
        } else {
            return ! empty($field) ? ($media[$media[$id]['extend']][$field] ?? '') : ($media[$media[$id]['extend']] ?? '');
        }
    }
}


if ( ! function_exists('get_media_class')) {
    /**
     * 根据标识实例化媒体类
     * @param string|number $media 媒体代号或ID
     * @param bool $throw 是否抛异常
     * @return \App\Common\Market\Base|null
     */
    function get_media_class($media, bool $throw = true)
    {
        if (is_numeric($media)) {
            $media = get_media_byid($media, 'code');
        }
        $class = '\\App\\Common\\Market\\' . ucfirst($media);
        if ( ! class_exists($class)) {
            if ($throw) {
                throw new \Exception("未知的媒体应用类型：$media");
            } else {
                trace("未知的媒体应用类型：$media", 'error');
            }
            return null;
        }
        return new $class();
    }
}


if ( ! function_exists('get_channel_byauth')) {
    /**
     * 根据权限值获取渠道ids
     * @param int $auth 权限值
     * @return array
     */
    function get_channel_byauth(int $auth = 0)
    {
        $channels = array_filter(config('CHANNEL'), function ($arr) use ($auth) {
            return in_array($auth, $arr['auth'] ?? []);
        });
        return array_column($channels ?: [], 'id');
    }
}


if ( ! function_exists('get_channel_byid')) {
    /**
     * 根据渠道id获取渠道信息
     * @param int $id 渠道id
     * @param string $field 仅返回指定字段
     * @return array|string
     */
    function get_channel_byid(int $id = 0, string $field = '')
    {
        foreach (config('CHANNEL') as $k => $v) {
            if ($v['id'] == $id) {
                return $field ? ($v[$field] ?? '') : $v;
            }
        }
        return '';
    }
}


if ( ! function_exists('get_channel_class')) {
    /**
     * 根据标识实例化渠道类
     * @param string|number $channel 渠道代号或ID
     * @param array $construct 实例化构造参数
     * @param bool $throw 是否抛异常
     */
    function get_channel_class($channel, array $construct = [], bool $throw = true)
    {
        if (is_numeric($channel)) {
            $channel = get_channel_byid($channel, 'code');
        }
        $class = '\\App\\Common\\Channel\\' . ucfirst($channel) . '\\' . ucfirst($channel);
        if ( ! class_exists($class)) {
            if ($throw) {
                throw new \Exception("未知的渠道类型：$channel");
            } else {
                trace("未知的渠道类型：$channel", 'error');
            }
            return null;
        }
        /** @var \App\Common\Channel\Base $class */
        return new $class($construct);
    }
}


if ( ! function_exists('is_tester')) {
    /**
     * 是否为测试员(uid,devid,ip……)
     * @param array|string $input 数据源
     * @param string $type 类型。如没有指定则默认会取uid,devid,ip这三个成员
     * @return bool
     */
    function is_tester(Request $request, $input = [], $type = '')
    {
        // 防止无限转发
        if (stripos($request->getUri()->getHost(), 'test-') !== false) {
            return false;
        }

        if ( ! $type) {
            $type = ['uid', 'devid', 'ip'];
            foreach ($type as $v) {
                if (call_user_func(__FUNCTION__, $request, $input[$v], $v)) {
                    return true;
                }
            }
            return false;
        }

        return RedisPool::invoke(function (Redis $redis) use ($input, $type) {
            $key = "Tester:$type:$input";
            return $redis->get($key);
        }, strtolower(APP_MODULE));
    }
}

if ( ! function_exists('forward_testserv')) {
    /**
     * 将请求转到test服
     * @return void
     */
    function forward_testserv(Request $request, $config = [])
    {
        $uri = $request->getUri();
        $swoole = $request->getSwooleRequest();
        $query = $uri->getQuery();
        $method = $request->getMethod();
        $host = 'test-' . $uri->getHost();

        $_body = $request->getBody()->__toString() ?: $swoole->rawContent();
        $params = array_merge($swoole->post ?: [], json_decode($_body, true) ?: [], json_decode(json_encode(simplexml_load_string($_body, 'SimpleXMLElement', LIBXML_NOCDATA)), true) ?: []);

        $url = $uri->getScheme() . '://' . (config('TESTER_BOX') ?: $host) . $uri->getPath() . ($query ? "?$query" : '');

        $result = hcurl(
            $url,
            $params,
            json_decode($_body, true) ? 'JSON' : $method,
            ['host' => $host] + $swoole->header,
            array_merge(['retryCallback' => false], $config)
        );
        if (empty($result) && (empty($config['resultType']) || $config['resultType'] === 'json')) {
            $result = [
                'code' => 555,
                'msg' => 'Test request error',
                'result' => []
            ];
        }
        return $result;
    }
}


if ( ! function_exists('hcurl')) {
    /**
     * 基于HttpClient封装的公共函数
     * @param string|array $url string时为要请求的完整网址和路径；数组时为便捷传参方式
     * @param array|string $data 请求参数，xml提交为string
     * @param string $method 提交方式：get|post|xml|json|put|delete|head|options|trace|patch
     * @param array $header 请求头
     * @param array $cfg 配置  resultType,retryCallback,retryTimes
     * @param array $option HttpClient的其它属性
     * @throws Exception|Error
     */
    function hcurl($url = '', $data = [], $method = 'post', $header = [], $cfg = [], $option = [])
    {
        $HttpRequest = new HttpRequest();
        return $HttpRequest->request('hCurl', $url, $data, $method, $header, $cfg, $option);
    }
}

if ( ! function_exists('curl')) {
    /**
     * 基于curl封装的公共函数
     * @param string|array $url string时为要请求的完整网址和路径；数组时为便捷传参方式
     * @param array|string $data 请求参数，xml提交为string
     * @param string $method 提交方式：get|post|xml|json|put|delete|head|options|trace|patch
     * @param array $header 请求头
     * @param array $cfg 配置  resultType,retryCallback,retryTimes
     * @param array $option curl的其它属性
     * @throws Exception|Error
     */
    function curl($url = '', $data = [], $method = 'post', $header = [], $cfg = [], $option = [])
    {
        $HttpRequest = new HttpRequest();
        return $HttpRequest->request('curl', $url, $data, $method, $header, $cfg, $option);
    }
}


if ( ! function_exists('call_phone')) {
    /**
     * 拨打指定用户组电话
     * @document https://www.ccloudalarm.com/alert
     * @param string $content 接听后播报的内容
     * @param array $config 配置数组
     * @return void
     * @throws \EasySwoole\HttpClient\Exception\InvalidUrl
     */
    function call_phone($content = '', $config = [])
    {
        if (empty($config)) {
            return;
        }
        $url = "https://www.ccloudalarm.com/api/v1/system/send_phone_alarm/";

        $params = [
            'receiver' => $config['receiver'], // 号码或者用户组
            'type' => 'phone',
            'title' => $config['title'] ?? '告警电话',
            'token' => $config['token'],
            'content' => $content,
        ];
        $resp = hcurl($url, $params, 'json', ['token' => $config['token']], ['resultType' => '', 'retryTimes' => 0, 'throw' => false]);
        $level = $resp->getStatusCode() === 200 ? 'info' : 'error';
        trace("[call_phone]params=" . var_export($params, true) . ',resp=' . var_export($resp->getBody(), true), $level);
    }
}


if ( ! function_exists('call_sms')) {
    /**
     * 短信通知
     * @document https://www.ccloudalarm.com/alert
     * @param string $title 短信标题(文档有但是收到短信没看到)
     * @param string $content 短信通知内容
     * @param array $config 配置数组
     * @return void
     * @throws \EasySwoole\HttpClient\Exception\InvalidUrl
     */
    function call_sms($title = '', $content = '', $config = [])
    {
        if (empty($config)) {
            return;
        }
        $url = "https://www.ccloudalarm.com/api/v1/system/send_sms_alarm/?token=$config[token]";

        $params = [
            'receiver' => $config['receiver'], // 号码或者用户组
            'type' => 'sms',
            'title' => $title,
            'content' => $content,
        ];

        $resp = hcurl($url, $params, 'json', ['token' => $config['token']], ['resultType' => '', 'retryTimes' => 0, 'throw' => false]);
        $level = $resp->getStatusCode() === 200 ? 'info' : 'error';
        trace("[call_sms]params=" . var_export($params, true) . ',resp=' . var_export($resp->getBody(), true), $level);
    }
}

if ( ! function_exists('is_http_protocol')) {
    /**
     * 判断url是否http协议
     * @param string $url
     * @return bool
     */
    function is_http_protocol($url): bool
    {
        return strpos($url, 'http://') === 0 || strpos($url, 'https://') === 0;
    }
}

if ( ! function_exists('is_stress_test')) {
    /**
     * 是否为压测环境：压测环境的 env.php 里会定义 STRESS_TEST 常量
     * 压测工具无法构造真实加密参数，压测环境下解密失败不中断请求，直接把原始参数当作业务参数使用
     * @return bool
     */
    function is_stress_test(): bool
    {
        return defined('STRESS_TEST') && STRESS_TEST;
    }
}

if ( ! function_exists('pres_forward')) {
    /**
     * dev/压测环境把本来要发给云商的参数转投到联调地址（config 的 PRES_URL），不调真实云商（短信、实名等按次收费）
     * 用 GET 提交；不重试、不抛异常：转投失败只记日志，不能影响业务流程，也不该让队列以为发送失败
     *
     * 返回 true 表示已处理，调用方直接按成功返回、不再调真实云商：
     *  - 正式环境：false
     *  - 压测环境：true（没配 PRES_URL 时只是不转投）
     *  - dev 环境：配了 PRES_URL 为 true；没配时由 $devFallback 决定，
     *    true 回退真实云商（如实名，避免联调时真名校验被静默跳过），false 同样直接按成功处理（如短信）
     *
     * @param string $tag 标识哪个功能、哪家云商，用于限频日志的 key，如 sms_tencent
     * @param array $params 本来要发给云商的参数
     * @param bool $devFallback dev 环境没配 PRES_URL 时是否回退真实云商
     * @return bool
     */
    function pres_forward(string $tag, array $params, bool $devFallback = false): bool
    {
        $stress = is_stress_test();
        if ( ! $stress && ! is_env('dev')) {
            return false;
        }
        $url = config('PRES_URL');
        if ( ! $url) {
            return $stress || ! $devFallback;
        }
        try {
            hcurl($url, $params, 'get', [], ['retryTimes' => 0, 'throw' => false]);
        } catch (\Throwable $e) {
            trace_limit("pres_forward_$tag", "转投 PRES_URL 失败 [$tag]：{$e->getMessage()}", 'error');
        }
        return true;
    }
}

if ( ! function_exists('trace_limit')) {
    /**
     * 限频日志：同一 $key 在本进程内 $interval 秒内只写一次，期间被省略的条数附在下一条日志里
     * 用于高频失败场景（依赖不可用、非法参数刷量），避免每个请求都加锁写盘
     * @param string $key 限频标识
     * @param string|array $log
     * @param string $level
     * @param string $category
     * @param int $interval 秒
     * @return void
     */
    function trace_limit(string $key, $log = '', $level = 'error', $category = 'debug', int $interval = 60)
    {
        static $last = [], $suppressed = [];
        $now = time();
        if (isset($last[$key]) && $now - $last[$key] < $interval) {
            $suppressed[$key] = ($suppressed[$key] ?? 0) + 1;
            return;
        }
        $last[$key] = $now;
        if ( ! empty($suppressed[$key])) {
            is_scalar($log) or $log = json_encode($log, JSON_UNESCAPED_UNICODE);
            $log .= "（上次记录后同类日志另有 {$suppressed[$key]} 条已省略）";
            $suppressed[$key] = 0;
        }
        trace($log, $level, $category);
    }
}

if ( ! function_exists('curl_hook_flag')) {
    /**
     * 该用哪个 curl 协程 Hook 标志，供 Runtime::enableCoroutine() 使用
     * 只开 curl：项目里的 Redis、MySQL、EasySwoole HttpClient 都是 Swoole 协程客户端，不依赖 TCP/SSL Hook；
     * 用 curl 的是腾讯云、阿里云 SDK（Guzzle）
     * @param bool $fallback 没有 curl-native 时是否退回 SWOOLE_HOOK_CURL
     *   消费进程可以退：同步请求够用，但退回后不支持 curl_multi，不要用 Guzzle 的异步请求（sendAsync、Pool 等）；
     *   HTTP worker 不退：并发高，退回后遇到 curl_multi 会出问题
     * @return int 没有可用的标志时返回 0
     */
    function curl_hook_flag(bool $fallback = true): int
    {
        // 没编译 curl-native 时 NATIVE_CURL 常量也可能有、但不起作用，要按类判断
        if (defined('SWOOLE_HOOK_NATIVE_CURL') && class_exists(\Swoole\Coroutine\Curl\Exception::class)) {
            return SWOOLE_HOOK_NATIVE_CURL;
        }
        return ($fallback && defined('SWOOLE_HOOK_CURL')) ? SWOOLE_HOOK_CURL : 0;
    }
}

if ( ! function_exists('go_safe')) {
    /**
     * 等同 go()，但兜住闭包里的所有异常
     * Swoole 4.8 下协程里未捕获的异常会让整个 worker 退出（容器实测），同进程正在处理的请求一起丢失
     * 同一位置的异常 10 秒内只记一次日志
     * @param callable $fn
     * @return int|false 协程 ID
     */
    function go_safe(callable $fn)
    {
        return go(function () use ($fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                trace_limit('go_safe_' . md5($e->getFile() . $e->getLine()), "协程异常：{$e->getMessage()} at {$e->getFile()}:{$e->getLine()}", 'error', 'debug', 10);
            }
        });
    }
}

if ( ! function_exists('exception_is_sensitive')) {
    /**
     * 判断异常文案是否可能包含敏感信息（服务器路径、内网地址、库表结构、连接信息、堆栈等）
     * 命中任一规则即视为敏感，不能原样返回给客户端
     * 项目可通过配置 EXCEPTION_SENSITIVE.class（类名前缀）、EXCEPTION_SENSITIVE.pattern（正则）追加规则
     * @param Throwable $throwable
     * @return bool
     */
    function exception_is_sensitive(\Throwable $throwable): bool
    {
        // PHP 引擎错误（TypeError、ParseError、ArgumentCountError 等）的文案通常带文件绝对路径和行号
        if ($throwable instanceof \Error) {
            return true;
        }

        // 框架与扩展层的异常（MySQL、Redis、连接池、Swoole、HTTP 客户端等），文案常带地址、库表或 SQL 细节
        $classes = array_merge(
            ['EasySwoole\\', 'Swoole\\', 'PDO', 'mysqli', 'Redis', 'GuzzleHttp\\'],
            (array)config('EXCEPTION_SENSITIVE.class')
        );
        $className = ltrim(get_class($throwable), '\\');
        foreach ($classes as $prefix) {
            if ($prefix && stripos($className, $prefix) === 0) {
                return true;
            }
        }

        $message = $throwable->getMessage();
        if (defined('EASYSWOOLE_ROOT') && strpos($message, EASYSWOOLE_ROOT) !== false) {
            return true;
        }
        $patterns = array_merge(
            [
                // 文件路径
                '/\.php\b/i',
                // IPv4 地址
                '/\b\d{1,3}(\.\d{1,3}){3}\b/',
                // 数据库错误
                '/SQLSTATE|SQL syntax|doesn\'t exist|Unknown column|Access denied|Duplicate entry|Deadlock|Lock wait timeout/i',
                // 存储组件名称，通常意味着连接或执行失败的底层信息
                '/\b(mysql|mysqli|redis|clickhouse|mongodb|elasticsearch)\b/i',
                // 堆栈
                '/Stack trace|#\d+ \S+\(\d+\)/',
            ],
            (array)config('EXCEPTION_SENSITIVE.pattern')
        );
        foreach ($patterns as $pattern) {
            if ($pattern && preg_match($pattern, $message)) {
                return true;
            }
        }
        return false;
    }
}

if ( ! function_exists('exception_default_message')) {
    /**
     * 系统异常时返回给客户端的通用文案
     * @return string
     */
    function exception_default_message(): string
    {
        try {
            $message = lang(\WonderGame\EsUtility\Common\Languages\Dictionary::BASECONTROLLERTRAIT_1);
        } catch (\Throwable $e) {
            // 未注册语言包或缺少该常量时 translate 会抛异常，不能让兜底逻辑本身再出错
            $message = '';
        }
        if ( ! is_string($message) || $message === '' || $message === \WonderGame\EsUtility\Common\Languages\Dictionary::BASECONTROLLERTRAIT_1) {
            $message = Code::getReasonPhrase(Code::CODE_INTERNAL_SERVER_ERROR);
        }
        return $message;
    }
}

if ( ! function_exists('exception_message')) {
    /**
     * 获取可以返回给客户端的异常文案，任何情况下都不包含堆栈
     *   1. 业务异常（HttpParamException、WarnException）原样返回
     *   2. 配置 SHOW_EXCEPTION_MSG 为 true 时原样返回；未配置时默认非 produce 环境原样返回
     *   3. $allowPlain 为 true 时，非敏感的普通异常原样返回（后台常用 \Exception 传递提示文案）
     *   4. 其余返回通用文案
     * @param Throwable $throwable
     * @param bool $allowPlain
     * @return string
     */
    function exception_message(\Throwable $throwable, bool $allowPlain = false): string
    {
        $message = $throwable->getMessage();
        if ($throwable instanceof HttpParamException || $throwable instanceof \WonderGame\EsUtility\Common\Exception\WarnException) {
            return $message;
        }

        $show = config('SHOW_EXCEPTION_MSG');
        if (is_null($show)) {
            $show = ! is_env('produce');
        }
        if ($show || ($allowPlain && ! exception_is_sensitive($throwable))) {
            return $message;
        }
        return exception_default_message();
    }
}