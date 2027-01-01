<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClient\Factory;

use DtmClient\DbBarrier;
use DtmClient\DbTransaction\DBTransactionInterface;
use Hyperf\Contract\ConfigInterface;
use Psr\Container\ContainerInterface;

class DbBarrierFactory
{
    public function __invoke(ContainerInterface $container): DbBarrier
    {
        return new DbBarrier(
            $container->get(DBTransactionInterface::class),
            $container->get(ConfigInterface::class)
        );
    }
}
