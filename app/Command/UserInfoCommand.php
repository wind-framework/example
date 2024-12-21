<?php

namespace App\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class UserInfoCommand extends Command
{

    protected function configure()
    {
        $this->setName('user:info')
            ->setDescription('Command description.');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $output->writeln('Hello World');
        print_r($_SERVER['argv']);
        getLogger('user_info_command')->info('Hello World');
        return self::SUCCESS;
    }

}
