<?php

namespace App\Command;

use Amp\ByteStream\Pipe;
use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\WritableIterableStream;
use Amp\Socket\ConnectContext;
use App\Model\Post2;
use App\Model\Soul;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Wind\Base\Config;
use Wind\Beanstalk\Beanstalk as BeanstalkClient;
use Wind\Console\Annotation\Command as AnnotationCommand;
use Wind\Db\Db;
use Wind\Memcache\Memcache;
use Wind\Queue\QueueFactory;
use Wind\Redis\Redis;
use Wind\Socket\SimpleTextClientException;
use Wind\Web\Stream;
use Wind\Web\Validator\ArrayValidator;
use Wind\Web\Validator\Expect;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;
use function Amp\Future\awaitAll;
use function Amp\Socket\connect;

#[AnnotationCommand]
#[AsCommand('test:playground')]
class TestCommand extends Command
{

    protected function configure()
    {
        $methods = $this->getTestMethods();
        $this
            ->addArgument('method', InputArgument::OPTIONAL, '要执行测试的具体方法,支持列表: '.join(', ', $methods));
    }

    private function getTestMethods()
    {
        $methods = [];

        $ref = new \ReflectionClass($this);
        foreach ($ref->getMethods() as $method) {
            if (str_starts_with($method->getName(), 'test') && $method->getDeclaringClass()->getName() == self::class) {
                $methods[] = lcfirst(substr($method->getName(), 4));
            }
        }

        return $methods;
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $method = $input->getArgument('method');

        if (!$method) {
            $helper = $this->getHelper('question');

            $question = new ChoiceQuestion(
                'Select the method you wants to run',
                // choices can also be PHP objects that implement __toString() method
                $this->getTestMethods(),
                0
            );

            $method = $helper->ask($input, $output, $question);
        }

        $method = 'test'.ucfirst($method);

        if (is_callable([$this, $method])) {
            try {
                di()->call($this->$method(...), ['input' => $input, 'output' => $output]);
                return self::SUCCESS;
            } catch (\Throwable $e) {
                $output->writeln('<error>'.fmtException($e, 10).'</>');
                return self::FAILURE;
            }
        } else {
            $output->writeln("<error>Method $method not found for test.</>");
            return self::FAILURE;
        }
    }

    private function testAmpSocket(OutputInterface $output)
    {
        $connectContext = (new ConnectContext)
            ->withConnectTimeout(3);

        try {
            $socket = connect('192.168.4.2:6378', $connectContext);

            $socket->write("INFO\n");

            $buffer = $socket->read();

            echo $buffer;

            $socket->close();
        } catch (\Throwable $e) {
            $class = $e::class;
            $output->writeln("<error>$class: {$e->getMessage()}</error>");
        }
    }

    private function testNewRedis(OutputInterface $output)
    {
        $redis = new Redis([
            'host' => '192.168.4.2',
            'db' => 3
            // 'auth' => '93SQSqn20Ybf'
        ]);

        // $keys = $redis->keys('*');
        // $output->writeln($keys);

        // $output->writeln($redis->type('requestbin-requests'));

        // $futures = [];
        // for ($i=0; $i<100; $i++) {
        //     $futures[] = async(function() use ($redis, $output) {
        //         $redis->set('test-expire', \time(), 5);
        //         $output->writeln($redis->get('test-expire'));
        //     });
        // }
        // await($futures);

        //理想的事务用法？
        // $transaction = $redis->multi();
        // try {
        //     $transaction->set('test2');
        //     $transaction->exec();
        // } catch (\Throwable $e) {
        //     $transaction->rollback();
        // }

        $features = [];

        $features[] = async(function() use ($redis, $output) {
            $redis->transaction(function($transaction) use ($output) {
                $output->writeln('transaction start');
                $transaction->set('test2', '123123123213213', 60);
                $transaction->set('test3', '123123123213213', 60);
                $output->writeln('transaction delay start');
                delay(3);
                $output->writeln('transaction delay end');
                throw new \Exception('discard??');
                $transaction->get('test3');
                $output->writeln('transaction end');
            });
        });

        $features[] = async(function() use ($redis, $output) {
            while (true) {
                $output->writeln("async 2 get..");
                $value = $redis->get('test');
                $output->writeln("async 2 get: ".$value);

                $output->writeln("async 2 set..");
                $redis->set('test', microtime(true));
                $output->writeln("async 2 set ok");
            }
        });

        awaitAll($features);

        $output->writeln((string)$redis->get('test3'));
    }

    private function testRedisProtocolError(OutputInterface $output)
    {
        $redis = asyncSafeResolve(Redis::class);

        $key = 'test-protocol-error';

        // $redis->set($key, str_repeat("abcdefghijklmnopqrstuvwxyz0123456789\n", 1000));

        for ($i=0; $i<100; $i++) {
            $str = $redis->get($key);
            echo $str;
        }
    }

    private function testBeanstalkPut(OutputInterface $output)
    {
        $client = new BeanstalkClient('192.168.4.2');

        $stats = $client->stats();

        $table = new Table($output);
        $table->setHeaders(['Key', 'Value']);
        $table->setRows(array_map(null, array_keys($stats), array_values($stats)));
        $table->render();

        $id = $client->put('Hello World'.str_repeat('abcefghijklmnopqrstuvwxyz0123456789', 1800));
        $output->writeln(sprintf("Put job id: %s", $id));
    }

    private function testBeanstalkReserve(OutputInterface $output)
    {
        $client = new BeanstalkClient('192.168.4.2');

        while (true) {
            $data = $client->reserve();
            $output->writeln(print_r($data, true));
            $client->delete($data['id']);
        }
    }

    private function testMemcache(OutputInterface $output)
    {
        $client = new Memcache('192.168.4.3');

        $client->flush();

        // $client->set('hello', 'Hello World', 60);
        // $data = $client->get('hello');

        // $output->writeln(var_export($data, true));

        // $output->writeln($client->version());

        // $client->delete('num');

        // $client->increment('num', 1, 10);
        // $data = $client->get('num');

        // $output->writeln(var_export($data, true));

        $stats = $client->stats('slabs');
        $output->writeln(var_export($stats, true));
    }

    private function testQueue(OutputInterface $output)
    {
        $queue = di()->get(QueueFactory::class)->get();
        $stats = $queue->stats();
        $output->writeln(var_export($stats, true));
    }

    private function testCache(OutputInterface $output)
    {
        $cache = cache();

        // $cache->set('hello', 'world');

        $cache->set('hello', 'N1N2N3', 0);

        $value = $cache->get('hello', 'None');

        // cache();

        $output->writeln($value);
    }

    private function testEnvVarType()
    {
        $config = di()->get(Config::class);

        var_dump($config->env('IS_REAL'));
        var_dump($config->env('NEGTIVE_NUM'));
        var_dump(env('NEGATIVE_NUM', 'robot'));
    }

    private function testValidator()
    {
        $data = [
            'id' => '1',
            'name' => 'b',
            'num' => 8,
            'desc' => ''
        ];

        $result = (new ArrayValidator($data))
            ->validate([
                'id' => Expect::int()->required()->default(0)->cast(),
                'num' => Expect::int()->range(5, 20)->required(),
                'name' => Expect::string()->required()->in('a', 'b', 'c'),
                'desc' => Expect::string()->default('Hello World')->trim()->required('desc 是必须的')
            ]);

        var_dump($result);
    }

    private function testCircularDependency()
    {
        [$errors, $values] = awaitAll([
            async(function() {
                $cache = cache();
                echo 'first get:';
                echo $cache->get('hello');
                echo "\n";
                return 111;
            }),
            async(function() {
                $cache = cache();
                echo 'second get:';
                echo $cache->get('hello');
                echo "\n";
                return 222;
            })
        ]);

        // [$errors, $values] = awaitAll([
        //     async(function() {
        //         delay(0.1);
        //         $cache = di()->get(Redis::class);
        //         echo 'first get:';
        //         echo $cache->get('hello');
        //         echo "\n";
        //         return 111;
        //     }),
        //     async(function() {
        //         delay(0.1);
        //         $cache = di()->get(Redis::class);
        //         echo 'second get:';
        //         echo $cache->get('hello');
        //         echo "\n";
        //         return 222;
        //     })
        // ]);

        if ($errors) {
            foreach ($errors as $e) {
                echo $e->getMessage();
            }
        }

        print_r($values);
    }

    public function testReflectionException()
    {
        $class = SimpleTextClientException::class;

        $ref = new \ReflectionClass($class);
        $e = $ref->newInstanceWithoutConstructor();

        echo $e;
    }

    public function testArgv()
    {
        print_r($_SERVER);
        print_r($_SERVER['argv']);
        echo PHP_BINARY;
    }

    public function testQueryBuilder()
    {
        $data = Db::table('soul')->limit(10)->indexBy('id')->orderBy(Db::raw('RAND()'))->fetchAll();

        foreach ($data as $row) {
            echo $row['id'].'. '.$row['title']."\n";
        }
    }

    public function testEloquentTimezone()
    {
        $array = Post2::query()->where('id', 1)->first()?->created_at->toString();
        print_r($array);
    }

    public function testStream()
    {
        $stream = Stream::create();

        async(function() use ($stream) {
            while ($stream->isReadable()) {
                echo "--read--\n";
                echo $stream->read(512)."\n";
                delay(0.1);
            }
        });

        for ($i=0; $i<100; $i++) {
            $content = str_repeat((string)$i, 10);
            echo "--write--\n";
            $stream->write($content);
            delay(0.1);
        }

        $stream->close();
    }

    public function testByteStream()
    {
        $stream = new WritableIterableStream(1024);

        async(function() use ($stream) {
            foreach ($stream->getIterator() as $row) {
                echo "--read--\n";
                echo $row."\n";
            }
        });

        for ($i=0; $i<100; $i++) {
            $content = str_repeat((string)$i, 10);
            echo "--write--\n";
            $stream->write($content);
            $stream->end();
            delay(0.01);
        }

        $stream->close();
    }

    public function testPipe()
    {
        $pipe = new Pipe(1024);
        $source = $pipe->getSource();
        $sink = $pipe->getSink();

        $ps = [];

        $ps[] = async(function() use ($source) {
            while (null !== $buffer = $source->read()) {
                echo "--read--\n";
                echo "$buffer\n";
            }
        });

        $ps[] = async(function() use ($sink) {
            for ($i=0; $i<100; $i++) {
                $content = str_repeat((string)$i, 10);
                echo "--write--\n";
                $sink->write($content);
                delay(0.01);
            }
            $sink->end();
        });

        await($ps);
    }

    public function testReadableStream()
    {
        $stream = new ReadableIterableStream((function() {
            for ($i=0; $i<100; $i++) {
                $content = str_repeat((string)$i, 10);
                echo "--write--\n";
                yield $content;
                delay(0.01);
            }
        })());

        while ($stream->isReadable()) {
            echo "--read--\n";
            echo $stream->read()."\n";
        }
    }

}
