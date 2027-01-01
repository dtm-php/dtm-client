<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClient\Factory;

use DtmClient\Barrier;
use DtmClient\Middleware\DtmMiddleware;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\HttpMessage\Server\Response as Psr7Response;
use Psr\Container\ContainerInterface;

class DtmMiddlewareFactory
{
    public function __invoke(ContainerInterface $container): DtmMiddleware
    {
        return new DtmMiddleware(
            $container->get(Barrier::class),
            new Psr7Response(),
            $container->get(ConfigInterface::class),
            $container->get(StdoutLoggerInterface::class)
        );
    }
}
