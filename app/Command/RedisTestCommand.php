<?php

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Wind\Console\Annotation\Command as AnnotationCommand;
use Wind\Redis\Command as RedisReply;
use Wind\Redis\Redis;

/**
 * Redis 客户端回归测试：RESP 协议解析（分片边界、嵌套、空值）+ 真实连接行为。
 *
 * 协议用例针对 wind-framework/redis 的历史缺陷，升级该包后建议跑一遍。
 */
#[AnnotationCommand]
#[AsCommand('redis:test', '运行 Redis 客户端协议与连接回归测试')]
class RedisTestCommand extends Command
{

    private int $fail = 0;
    private ?OutputInterface $output = null;

    protected function configure()
    {
        $this
            ->addOption('size', null, InputOption::VALUE_REQUIRED, '大哈希测试的字段数', 20000);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $size = max(1000, (int)$input->getOption('size'));
        $this->output = $output;

        $this->protocolTests();

        $redis = new Redis();
        $prefix = 'redis-test:'.getmypid().':'.bin2hex(random_bytes(4)).':';
        $bigHash = $prefix.'hash';
        $bigBulk = $prefix.'bulk';
        $txKey = $prefix.'tx';
        $emptyList = $prefix.'empty-list';

        try {
            $this->connectionTests($redis, $size, $bigHash, $bigBulk, $txKey, $emptyList);
        } catch (\Throwable $e) {
            $this->fail++;
            $output->writeln('<error>连接测试异常: '.get_class($e).': '.$e->getMessage().'</error>');
        } finally {
            foreach ([$bigHash, $bigBulk, $txKey, $emptyList] as $key) {
                try {
                    $redis->del($key);
                } catch (\Throwable $e) {
                    // 清理失败不影响测试结论
                }
            }
        }

        if ($this->fail > 0) {
            $output->writeln("<error>共 {$this->fail} 项失败</error>");
            return self::FAILURE;
        }
        $output->writeln('<info>全部通过</info>');
        return self::SUCCESS;
    }

    private function check(string $name, bool $ok, string $detail = ''): void
    {
        if (!$ok) {
            $this->fail++;
        }
        $this->output->writeln(
            ($ok ? '<info>PASS</info> ' : '<error>FAIL</error> ').$name.($detail !== '' ? "  ($detail)" : '')
        );
    }

    /**
     * 独立执行一项测试，单项异常不影响后续测试
     */
    private function attempt(string $name, callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->fail++;
            $this->output->writeln('<error>FAIL</error> '.$name.'  '.get_class($e).': '.$e->getMessage());
        }
    }

    // ---------------- 协议层（无需连接，反射直测） ----------------

    private function protocolTests(): void
    {
        $probe = (new \ReflectionClass(Redis::class))->newInstanceWithoutConstructor();
        $bytes = \Closure::bind(fn (string $b) => $this->bytes($b), $probe, Redis::class);

        $replyCommand = new RedisReply('TEST', []);
        $decode = \Closure::bind(fn (string $b) => $this->decode($b), $replyCommand, RedisReply::class);

        // 数组响应逐字节分割：每个分割点都不得抛异常（历史 ValueError 回归点），
        // 返回值只能是 0（不完整）或完整长度
        $cases = [
            "*3\r\n\$3\r\nfoo\r\n\$0\r\n\r\n\$-1\r\n",
            "*4\r\n:1\r\n:-99\r\n+OK\r\n\$5\r\nhello\r\n",
            "*2\r\n\$7\r\nid12345\r\n\$9\r\n汉字段\r\n",
        ];
        foreach ($cases as $i => $reply) {
            $len = strlen($reply);
            $ok = true;
            for ($split = 1; $split < $len; $split++) {
                try {
                    $r = $bytes(substr($reply, 0, $split));
                    if ($r !== 0 && $r !== $len) {
                        $ok = false;
                        $this->output->writeln("  case$i split $split: unexpected length $r");
                    }
                } catch (\Throwable $e) {
                    $ok = false;
                    $this->output->writeln("  case$i split $split threw: ".get_class($e).': '.$e->getMessage());
                }
            }
            $this->check("case$i 分片边界扫描", $ok && $bytes($reply) === $len);
        }

        [, $v] = $decode("*3\r\n\$3\r\nfoo\r\n\$0\r\n\r\n\$-1\r\n");
        $this->check('decode 空/null bulk', $v === ['foo', '', null], json_encode($v));

        [, $v] = $decode("*4\r\n:1\r\n:-99\r\n+OK\r\n\$5\r\nhello\r\n");
        $this->check('decode 整数/简单/错误/字符串', $v === [1, -99, 'OK', 'hello'], json_encode($v));

        $nested = "*2\r\n\$1\r\n0\r\n*2\r\n\$1\r\na\r\n\$1\r\nb\r\n";
        $this->check('嵌套包长度', $bytes($nested) === strlen($nested));
        [, $v] = $decode($nested);
        $this->check('嵌套 decode', $v === ['0', ['a', 'b']], json_encode($v));

        $this->check('顶层 bulk', $bytes("\$5\r\nhello\r\n") === 11 && $decode("\$5\r\nhello\r\n")[1] === 'hello');
        $this->check('顶层 null bulk', $bytes("\$-1\r\n") === 5 && $decode("\$-1\r\n")[1] === null);
        $this->check('顶层 null array', $bytes("*-1\r\n") === 5 && $decode("*-1\r\n")[1] === null);
        $this->check('顶层 integer', $decode(":42\r\n")[1] === 42);
        $this->check('顶层 error', $decode("-ERR boom\r\n") === ['-', 'ERR boom']);
    }

    // ---------------- 真实连接 ----------------

    private function connectionTests(Redis $redis, int $size, string $bigHash, string $bigBulk, string $txKey, string $emptyList): void
    {
        $this->attempt('PING', function () use ($redis) {
            $redis->ping();
            $info = (string)$redis->info('server');
            preg_match('/redis_version:(\S+)/', $info, $m);
            $this->check('PING', true, $m[1] ?? '');
        });

        $this->attempt('transaction EXEC 嵌套解析', function () use ($redis, $txKey) {
            $r = $redis->transaction(function ($t) use ($txKey) {
                $t->hSet($txKey, 'a', 1);
                $t->hSet($txKey, 'b', 2);
            });
            $this->check('transaction EXEC 嵌套解析', $r === [1, 1], json_encode($r));
        });

        $this->attempt('GET 不存在的 key 返回 null', function () use ($redis, $txKey) {
            $this->check('GET 不存在的 key 返回 null', $redis->get($txKey.':missing') === null);
        });

        $this->attempt('空数组响应', function () use ($redis, $txKey) {
            $this->check('空数组响应', $redis->lRange($txKey.':missing-list', 0, -1) === []);
        });

        // 注意：Redis < 6.0 的 BLPOP 超时只接受整数，不能用浮点
        $this->attempt('blPop 超时返回 null', function () use ($redis, $emptyList) {
            $this->check('blPop 超时返回 null', $redis->blPop([$emptyList], 1) === null);
        });

        $this->attempt('100KB bulk 跨分片', function () use ($redis, $bigBulk) {
            $redis->set($bigBulk, str_repeat('x', 100000));
            $r = $redis->get($bigBulk);
            $this->check('100KB bulk 跨分片', is_string($r) && strlen($r) === 100000);
        });

        $this->attempt("hKeys $size 字段", function () use ($redis, $bigHash, $size) {
            $t = microtime(true);
            for ($c = 0; $c < $size; $c += 1000) {
                $batch = [];
                for ($i = $c; $i < min($c + 1000, $size); $i++) {
                    $batch['id'.$i] = 'v'.$i;
                }
                $redis->hMSet($bigHash, $batch);
            }
            $seedTime = microtime(true) - $t;

            $t = microtime(true);
            $keys = $redis->hKeys($bigHash);
            $this->check(
                "hKeys $size 字段",
                count($keys) === $size,
                sprintf('seed %.2fs, read %.3fs', $seedTime, microtime(true) - $t)
            );
        });

        // HSCAN 返回嵌套数组（旧解析器直接不可用），顺带验证游标全量遍历
        $this->attempt('HSCAN 全量游标遍历', function () use ($redis, $bigHash, $size) {
            $t = microtime(true);
            $cursor = '0';
            $n = 0;
            do {
                $page = $redis->call('HSCAN', [$bigHash, $cursor, 'COUNT', 5000]);
                $cursor = (string)$page[0];
                $n += intdiv(count($page[1]), 2);
            } while ($cursor !== '0' && microtime(true) - $t < 30);
            $this->check(
                'HSCAN 全量游标遍历',
                $n === $size && $cursor === '0',
                sprintf('%d fields, %.3fs', $n, microtime(true) - $t)
            );
        });
    }

}
