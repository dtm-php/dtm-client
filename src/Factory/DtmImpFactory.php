<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClient\Factory;

use DtmClient\DBSpecial\DBSpecialInterface;
use DtmClient\DbTransaction\DBTransactionInterface;
use DtmClient\DtmImp;
use Hyperf\Contract\ConfigInterface;
use Psr\Container\ContainerInterface;

class DtmImpFactory
{
    public function __invoke(ContainerInterface $container): DtmImp
    {
        return new DtmImp(
            $container->get(DBSpecialInterface::class),
            $container->get(DBTransactionInterface::class),
            $container->get(ConfigInterface::class)
        );
    }
}
