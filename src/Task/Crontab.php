<?php


namespace WonderGame\EsUtility\Task;

use EasySwoole\Task\AbstractInterface\TaskInterface;

/**
 * Crontab通用模板类
 */
class Crontab implements TaskInterface
{
    /**
     * args 里允许求值的函数，其余一律拒绝
     */
    const ALLOWED_FUNCTIONS = ['time', 'strtotime', 'date'];

    /**
     * 表达式最大长度，防止构造超长表达式
     */
    const MAX_EXPR_LENGTH = 1000;

    /**
     * 此类参数
     * @var array
     */
    protected $data = [];

    /**
     * 业务类的参数
     * @var array
     */
    protected $args = [];

    public function __construct($data, $args = [])
    {
        // 参数校验已在外部处理
        $this->data = $data;
        $this->args = $args;
    }

    public function onException(\Throwable $throwable, int $taskId, int $workerIndex)
    {
        // 异常处理
        \EasySwoole\EasySwoole\Trigger::getInstance()->throwable($throwable);
        return '执行失败： ' . __CLASS__;
    }

    public function run(int $taskId, int $workerIndex)
    {
        $data = is_array($this->args) ? $this->args : [];

        foreach ($data as $k => $v) {
            // 解析指定函数：只支持 time()/date()/strtotime() 及其算术/拼接，不再 eval
            if (is_string($v) && preg_match('/date\s*\(|time\s*\(|strtotime\s*\(/i', $v)) {
                $resolved = self::evalExpression($v);
                if ($resolved !== null) {
                    $data[$k] = $resolved;
                } else {
                    \EasySwoole\EasySwoole\Logger::getInstance()->log("crontab args[{$k}] 表达式不合法，已忽略: {$v}", 'error');
                }
            }
        }

        list($className, $method) = $this->resolveRunClass($this->data['eclass'] ?? '', $this->data['method'] ?? '');

        $start = round(microtime(true), 4) * 10000;
        call_user_func([new $className(), $method], $data);
        $end = round(microtime(true), 4) * 10000;

        $diff = $end - $start;
        if ($diff >= 10000) {
            return '耗时: [' . ($diff / 10000) . 's]';
        } else {
            return '耗时: [' . ($diff / 10) . 'ms]';
        }
    }

    /**
     * 只允许执行配置命名空间（默认 App\Crontab）下的公开实例方法
     * @param mixed $className
     * @param mixed $method
     * @return array [className, method]
     */
    protected function resolveRunClass($className, $method)
    {
        if ( ! is_string($className) || ! is_string($method)) {
            throw new \RuntimeException('crontab 参数异常');
        }
        $namespace = (function_exists('config') && config('CRONTAB.namespace')) ?: '\\App\\Crontab';
        $namespace = trim($namespace, '\\') . '\\';
        $className = ltrim($className, '\\');
        if ($className === '') {
            throw new \RuntimeException('crontab eclass 为空');
        }
        if (strpos($className, '\\') === false) {
            $className = $namespace . ucfirst($className);
        }
        if (strpos($className, $namespace) !== 0) {
            throw new \RuntimeException("crontab class 不在允许的命名空间内: {$className}");
        }
        if ( ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $method) || strpos($method, '__') === 0) {
            throw new \RuntimeException("crontab method 非法: {$method}");
        }
        if ( ! class_exists($className)) {
            throw new \RuntimeException("crontab class 不存在: {$className}");
        }
        $Ref = new \ReflectionClass($className);
        if ( ! $Ref->hasMethod($method)) {
            throw new \RuntimeException("crontab method 不存在: {$className}::{$method}");
        }
        $RefMethod = $Ref->getMethod($method);
        if ( ! $RefMethod->isPublic() || $RefMethod->isStatic() || $RefMethod->isConstructor()) {
            throw new \RuntimeException("crontab method 不可调用: {$className}::{$method}");
        }
        return [$className, $method];
    }

    /**
     * 安全求值 crontab args 表达式，不支持或语法错误返回 null
     * @param string $expr
     * @return mixed|null
     */
    protected static function evalExpression(string $expr)
    {
        try {
            if (strlen($expr) > self::MAX_EXPR_LENGTH) {
                return null;
            }
            $tokens = self::tokenize($expr);
            if (empty($tokens)) {
                return null;
            }
            $pos = 0;
            $value = self::parseAdd($tokens, $pos);
            if ($pos !== count($tokens)) {
                return null;
            }
            return $value;
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected static function tokenize(string $expr): array
    {
        $tokens = [];
        $len = strlen($expr);
        $i = 0;
        while ($i < $len) {
            $c = $expr[$i];
            if (ctype_space($c)) {
                $i++;
                continue;
            }
            $rest = substr($expr, $i);
            if (preg_match('/^\d+(?:\.\d+)?/', $rest, $m)) {
                $tokens[] = ['num', strpos($m[0], '.') === false ? intval($m[0]) : floatval($m[0])];
                $i += strlen($m[0]);
                continue;
            }
            if ($c === "'" || $c === '"') {
                $quote = $c;
                $i++;
                $str = '';
                $closed = false;
                while ($i < $len) {
                    $ch = $expr[$i];
                    if ($ch === '\\' && $i + 1 < $len) {
                        $next = $expr[$i + 1];
                        if ($next === $quote || $next === '\\') {
                            $str .= $next;
                            $i += 2;
                            continue;
                        }
                    }
                    if ($ch === $quote) {
                        $i++;
                        $closed = true;
                        break;
                    }
                    $str .= $ch;
                    $i++;
                }
                if ( ! $closed) {
                    throw new \InvalidArgumentException('字符串未闭合');
                }
                $tokens[] = ['str', $str];
                continue;
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*/', $rest, $m)) {
                $tokens[] = ['ident', strtolower($m[0])];
                $i += strlen($m[0]);
                continue;
            }
            if (strpos('+-*/.(),', $c) !== false) {
                $tokens[] = ['op', $c];
                $i++;
                continue;
            }
            throw new \InvalidArgumentException("非法字符: {$c}");
        }
        return $tokens;
    }

    protected static function parseAdd(array $tokens, int &$pos)
    {
        $value = self::parseMul($tokens, $pos);
        while (isset($tokens[$pos]) && $tokens[$pos][0] === 'op' && in_array($tokens[$pos][1], ['+', '-', '.'], true)) {
            $op = $tokens[$pos][1];
            $pos++;
            $right = self::parseMul($tokens, $pos);
            if ($op === '.') {
                $value = (string)$value . (string)$right;
            } else {
                if ( ! is_numeric($value) || ! is_numeric($right)) {
                    throw new \InvalidArgumentException('非法算术运算');
                }
                $value = $op === '+' ? $value + $right : $value - $right;
            }
        }
        return $value;
    }

    protected static function parseMul(array $tokens, int &$pos)
    {
        $value = self::parseUnary($tokens, $pos);
        while (isset($tokens[$pos]) && $tokens[$pos][0] === 'op' && in_array($tokens[$pos][1], ['*', '/'], true)) {
            $op = $tokens[$pos][1];
            $pos++;
            $right = self::parseUnary($tokens, $pos);
            if ( ! is_numeric($value) || ! is_numeric($right)) {
                throw new \InvalidArgumentException('非法算术运算');
            }
            if ($op === '*') {
                $value = $value * $right;
            } else {
                if ($right == 0) {
                    throw new \InvalidArgumentException('除数为0');
                }
                $value = $value / $right;
            }
        }
        return $value;
    }

    protected static function parseUnary(array $tokens, int &$pos)
    {
        if (isset($tokens[$pos]) && $tokens[$pos][0] === 'op' && in_array($tokens[$pos][1], ['+', '-'], true)) {
            $op = $tokens[$pos][1];
            $pos++;
            $value = self::parseUnary($tokens, $pos);
            if ( ! is_numeric($value)) {
                throw new \InvalidArgumentException('非法一元运算');
            }
            return $op === '-' ? -$value : +$value;
        }
        return self::parsePrimary($tokens, $pos);
    }

    protected static function parsePrimary(array $tokens, int &$pos)
    {
        if ( ! isset($tokens[$pos])) {
            throw new \InvalidArgumentException('表达式不完整');
        }
        list($type, $val) = $tokens[$pos];
        if ($type === 'num' || $type === 'str') {
            $pos++;
            return $val;
        }
        if ($type === 'op' && $val === '(') {
            $pos++;
            $value = self::parseAdd($tokens, $pos);
            if ( ! isset($tokens[$pos]) || $tokens[$pos] !== ['op', ')']) {
                throw new \InvalidArgumentException('括号不匹配');
            }
            $pos++;
            return $value;
        }
        if ($type === 'ident') {
            if ( ! in_array($val, self::ALLOWED_FUNCTIONS, true)) {
                throw new \InvalidArgumentException("不允许的函数: {$val}");
            }
            $pos++;
            if ( ! isset($tokens[$pos]) || $tokens[$pos] !== ['op', '(']) {
                throw new \InvalidArgumentException('函数调用格式错误');
            }
            $pos++;
            $args = [];
            if ( ! isset($tokens[$pos]) || $tokens[$pos] !== ['op', ')']) {
                while (true) {
                    $args[] = self::parseAdd($tokens, $pos);
                    if ( ! isset($tokens[$pos])) {
                        throw new \InvalidArgumentException('函数调用未闭合');
                    }
                    if ($tokens[$pos] === ['op', ',']) {
                        $pos++;
                        continue;
                    }
                    if ($tokens[$pos] === ['op', ')']) {
                        break;
                    }
                    throw new \InvalidArgumentException('函数参数格式错误');
                }
            }
            if ( ! isset($tokens[$pos]) || $tokens[$pos] !== ['op', ')']) {
                throw new \InvalidArgumentException('函数调用未闭合');
            }
            $pos++;
            return self::callFunction($val, $args);
        }
        throw new \InvalidArgumentException('表达式解析失败');
    }

    protected static function callFunction(string $name, array $args)
    {
        switch ($name) {
            case 'time':
                if (count($args) !== 0) {
                    throw new \InvalidArgumentException('time() 不支持参数');
                }
                return time();
            case 'strtotime':
                if (count($args) !== 1 || ! is_string($args[0])) {
                    throw new \InvalidArgumentException('strtotime() 参数错误');
                }
                $ts = strtotime($args[0]);
                if ($ts === false) {
                    throw new \InvalidArgumentException('strtotime() 解析失败');
                }
                return $ts;
            case 'date':
                if (count($args) < 1 || count($args) > 2 || ! is_string($args[0])) {
                    throw new \InvalidArgumentException('date() 参数错误');
                }
                $ts = count($args) === 2 ? $args[1] : time();
                if ( ! is_numeric($ts)) {
                    throw new \InvalidArgumentException('date() 时间戳错误');
                }
                return date($args[0], (int)$ts);
        }
        throw new \InvalidArgumentException("不允许的函数: {$name}");
    }
}
