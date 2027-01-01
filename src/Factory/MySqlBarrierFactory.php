<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClient\Factory;

use DtmClient\DbTransaction\DBTransactionInterface;
use DtmClient\MySqlBarrier;
use Hyperf\Contract\ConfigInterface;
use Psr\Container\ContainerInterface;

class MySqlBarrierFactory
{
    public function __invoke(ContainerInterface $container): MySqlBarrier
    {
        return new MySqlBarrier(
            $container->get(DBTransactionInterface::class),
            $container->get(ConfigInterface::class)
        );
    }
}
