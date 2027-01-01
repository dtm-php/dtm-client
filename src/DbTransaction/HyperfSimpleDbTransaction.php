<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClient\DbTransaction;

use DtmClient\Config\DatabaseConfigInterface;
use Exception;
use Hyperf\DB\DB;

class HyperfSimpleDbTransaction extends AbstractTransaction
{
    public function __construct(DatabaseConfigInterface $config)
    {
        $this->databaseConfig = $config;
    }

    public function beginTransaction()
    {
        DB::beginTransaction();
    }

    public function commit()
    {
        DB::commit();
    }

    public function rollback()
    {
        DB::rollback();
    }

    public function execute(string $sql, array $bindings = []): int
    {
        return DB::execute($sql, $bindings);
    }

    public function query(string $sql, array $bindings = []): bool|array
    {
        return DB::query($sql, $bindings);
    }

    public function connection()
    {
        throw new Exception('Not implemented');
    }
}
