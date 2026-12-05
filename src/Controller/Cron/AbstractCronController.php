<?php

namespace App\Controller\Cron;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;

abstract class AbstractCronController extends AbstractController
{
    protected function runCommand(KernelInterface $kernel, $command, $options): Response
    {
        $application = new Application($kernel);
        $application->setAutoExit(false);

        unset($options['command']);
        $options = array_merge(['command' => $command], $options);
        $input = new ArrayInput($options);

        // You can use NullOutput() if you don't need the output
        $output = new BufferedOutput();
        $exitCode = $application->run($input, $output);

        // A failed command must fail the request, or App Engine records the cron run as a success
        return new Response($output->fetch(), $exitCode === Command::SUCCESS ? Response::HTTP_OK : Response::HTTP_INTERNAL_SERVER_ERROR);
    }
}
