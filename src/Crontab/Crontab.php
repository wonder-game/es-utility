<?php


namespace WonderGame\EsUtility\Crontab;

use Cron\CronExpression;
use EasySwoole\Component\AtomicManager;
use EasySwoole\EasySwoole\Crontab\AbstractCronTask;
use EasySwoole\EasySwoole\Task\TaskManager;
use EasySwoole\EasySwoole\Trigger;
use EasySwoole\Task\AbstractInterface\TaskInterface;
use EasySwoole\Utility\File;
use WonderGame\EsUtility\Crontab\Driver\Interfaces;
use WonderGame\EsUtility\Crontab\Driver\Mysql;
use WonderGame\EsUtility\Task\Crontab as CrontabTemplate;

class Crontab extends AbstractCronTask
{
    const KEY_CRONTAB_DELIVERY_TIMEOUT = 'crontab_delivery_timeout';
    // 启用（到点，也就是时间符合才运行）
    const STATUS_ENABLED = 0;
    // 禁用（不运行）
    const STATUS_DISABLED = 1;
    // 只运行一次（到点运行后会变成禁用）
    const STATUS_ONCE = 2;
    // 马上运行（1分钟后就运行，完成后会变成启用）
    const STATUS_RUNNOW = 3;

    protected $tableName = 'crontab';

    public static function getRule(): string
    {
        return '* * * * *';
    }

    public static function getTaskName(): string
    {
        $arr = explode('\\', static::class);
        return end($arr);
    }

    public function onException(\Throwable $throwable, int $taskId, int $workerIndex)
    {
        Trigger::getInstance()->throwable($throwable);
        return '执行失败： ' . __CLASS__;
    }

    public function throwable($row, string $message)
    {
        trace($message . ', task status=' . json_encode(TaskManager::getInstance()->status()), 'error');
        $text = implode(" \n\n ", [
            '### **Crontab异常**',
            '- 服务器: ' . config('SERVNAME'),
            '- 项 目：' . config('SERVER_NAME'),
            "- id: {$row['id']}",
            "- name: {$row['name']}",
            "- 详 情：$message",
        ]);
        notice($text);
    }

    public function run(int $taskId, int $workerIndex)
    {
        $config = config('CRONTAB');
        $Drive = $this->driver($config['driver']);
        $backupFile = $config['backup'] ?: (config('LOG.dir') . '/crontab.data');

        try {
            $list = $Drive->list();
            // 成功记录到文件, todo 运行一次的任务此时还未修改
            $this->backupFile($backupFile, $list);
        } catch (\Exception|\Throwable $e) {
            // 失败降级从文件读取
            if ( ! file_exists($backupFile) || ! ($str = file_get_contents($backupFile))) {
                // 连文件都没有，说明从未正常运行过
                throw $e;
            }
            $list = json_decode($str, true);
        }

        if (empty($list) || ! is_array($list)) {
            return;
        }

        // eclass 会去掉前导反斜杠再比较，命名空间也要统一去掉前导反斜杠并带结尾反斜杠
        $namespace = trim((string)$config['namespace'], '\\') ?: 'App\\Crontab';
        $namespace = $namespace . '\\';

        $task = TaskManager::getInstance();

        foreach ($list as $value) {
            if ( ! CronExpression::isValidExpression($value['rule'])) {
                $this->throwable($value, "运行规则设置错误 {$value['rule']}");
                continue;
            }

            $runNow = $value['status'] == self::STATUS_RUNNOW;
            if ( ! $runNow && ! (CronExpression::factory($value['rule'])->isDue())) {
                // 时间未到
                continue;
            }

            $args = $value['args'] ?: [];
            if (is_string($args)) {
                $args = json_decode($args, true);
            }
            if ( ! is_array($args)) {
                $this->throwable($value, "定时任务参数解析失败: args=" . var_export($value['args'], true));
                continue;
            }

            $runClass = ltrim((string)($value['eclass'] ?? ''), '\\');
            if ($runClass !== '' && strpos($runClass, '\\') === false) {
                $runClass = ltrim($namespace, '\\') . ucfirst($runClass);
            }
            $method = (string)($value['method'] ?? '');
            // eclass 只能是配置命名空间下的类，禁止通过完整类名调用任意类的任意方法
            if (
                $runClass === ''
                || strpos($runClass, $namespace) !== 0
                || ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $method)
                || strpos($method, '__') === 0
                || ! class_exists($runClass)
            ) {
                $this->throwable($value, "参数异常: run class: $runClass, run method: $method");
                continue;
            }
            $Ref = new \ReflectionClass($runClass);
            if ( ! $Ref->hasMethod($method)) {
                $this->throwable($value, "参数异常: run class: $runClass, run method: $method");
                continue;
            }
            $RefMethod = $Ref->getMethod($method);
            if ( ! $RefMethod->isPublic() || $RefMethod->isStatic() || $RefMethod->isConstructor()) {
                $this->throwable($value, "参数异常: run class: $runClass, run method: $method");
                continue;
            }
            $runClass = '\\' . $runClass;
            $value['eclass'] = $runClass;

            try {
                $instance = $this->tplInstance($value, $args);
            } catch (\Throwable $e) {
                // 单个任务的模板类配置错误不影响其他任务
                $this->throwable($value, "任务模板实例化失败: {$e->getMessage()}");
                continue;
            }
            // 投递给异步任务
            $finish = $task->async($instance, function ($reply, $taskId, $workerIndex) use ($value) {
                trace("[CRONTAB] SUCCESS id={$value['id']}, name={$value['name']}, reply={$reply}, workerIndex={$workerIndex}, taskid={$taskId}");
            });
            if ($finish > 0) {
                if ($value['status'] == self::STATUS_ONCE) {
                    $Drive->update($value['id'], self::STATUS_DISABLED);
                } elseif ($value['status'] == self::STATUS_RUNNOW) {
                    $Drive->update($value['id'], self::STATUS_ENABLED);
                }
                continue;
            }

            // 返回值 -7 需要处理
            $finish === -7 && $this->handleDeliveryTimeout();
            $this->throwable($value, "投递失败: 返回值={$finish}, id={$value['id']}, name={$value['name']}");
        }
    }

    protected function driver($name = 'Mysql'): Interfaces
    {
        if (empty($name)) {
            $name = Mysql::class;
        }
        // 允许自定义
        if (strpos($name, '\\') !== false) {
            $Ref = new \ReflectionClass($name);
            if ($Ref->implementsInterface(Interfaces::class)) {
                return $Ref->newInstance();
            } else {
                throw new \Exception($name . ' Please implements Interfaces');
            }
        } else {
            $Ref = new \ReflectionClass(static::class);
            $nameSpace = $Ref->getNamespaceName();
            $name = $nameSpace . '\\Driver\\' . ucfirst($name);
            if (class_exists($name)) {
                return new $name();
            } else {
                throw new \Exception("Class Not found: $name");
            }
        }
    }

    protected function backupFile($filename, $data = [])
    {
        $dir = dirname($filename);
        if (File::createDirectory($dir)) {
            $fp = fopen($filename, 'w+');
            fwrite($fp, json_encode($data, JSON_UNESCAPED_UNICODE));
            fclose($fp);
        }
    }

    /**
     * 模板实例
     * @param array $row 单个crontab行
     * @param array $params 模板类实例化参数
     * @return TaskInterface
     */
    protected function tplInstance($row = [], $params = []): TaskInterface
    {
        $dftTpl = CrontabTemplate::class;
        $className = $row['rclass'] ?: $dftTpl;
        // 默认命名空间，跟随CrontabTemplate
        if (strpos($className, '\\') === false) {
            $Ref = new \ReflectionClass($dftTpl);
            $nameSpace = $Ref->getNamespaceName();
            $className = $nameSpace . '\\' . ucfirst($className);
        }

        $RefFull = new \ReflectionClass($className);
        if ($RefFull->implementsInterface(TaskInterface::class)) {
            return $RefFull->newInstance($row, $params);
        } else {
            trace("$className 异步任务模板未实现TaskInterface接口, 已使用默认模板", 'error');
            return new $dftTpl($row, $params);
        }
    }

    /**
     * 处理任务投递超时(投递异步任务返回-7)
     * 累积到N个-7，就生成文件，并清零计数器，靠linux的crontab检测到这个文件就把admin重启，并删除文件
     */
    protected function handleDeliveryTimeout()
    {
        // 采用 ES 自带的原子计数器计数

        // 请在registerCrontab注册一下该key的计数器，不注册则不处理
        $ato = AtomicManager::getInstance()->get(self::KEY_CRONTAB_DELIVERY_TIMEOUT);
        if ( ! $ato) {
            return;
        }

        $ato->add(1);

        // 如果超过指定次数，则重置计数器并生成 lock 文件
        // linux的crontab检测到这个文件就把admin重启，并删除文件
        $times = $ato->get();
        if ($times > config('crontab_delivery')) {
            $lockfile = config('LOG.dir') . '/crontab.lock';
            file_put_contents($lockfile, 'locked' . $times);

            $ato->set(0);
        }
    }
}
