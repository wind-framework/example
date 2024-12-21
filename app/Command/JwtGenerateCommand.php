<?php

namespace App\Command;

use Firebase\JWT\JWT;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class JwtGenerateCommand extends Command
{

    protected function configure()
    {
        $this->setName('jwt:generate')
            ->setDescription('生成 JWT Token.');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $jwt = config('auth.jwt');

        $payload = [
            'iss' => 'jwt:generate', //jwt签发者（如：由哪个地址接口签发或由哪种登录方式签发，标记签发来源）
            // 'aud' => 'http://example.com', //接收jwt的一方（如：接收端是 Android，iOS 还是 Web 平台，或某个特定的网址下等）
            'sub' => 1, //jwt所面向的用户（通常是用户 ID）
            'iat' => time(), //jwt的签发时间
            'exp' => time() + 86400, //jwt的过期时间，这个过期时间必须要大于签发时间（永远有效的 Token 可以不用这个字段，组件解码时会自动拒绝这个时间之后的 Token，抛出 Firebase\JWT\ExpiredException）
            // 'nbf' => time() + 60, //定义在什么时间之前，该jwt都是不可用的.（如果是立即生效的 Token 可以不用这个字段，组件解码时会自动拒绝这个时间之前的 Token，抛出 Firebase\JWT\BeforeValidException）
            'jti' => uniqid() //jwt的唯一身份标识，主要用来作为一次性token,从而回避重放攻击。
        ];

        $jwt = JWT::encode($payload, $jwt['key'], $jwt['algorithm']);

        $output->writeln($jwt);

        return self::SUCCESS;
    }

}
