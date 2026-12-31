<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClient;

use DtmClient\Constants\Branch;
use DtmClient\Constants\Operation;
use DtmClient\DBSpecial\DBSpecialInterface;
use DtmClient\DbTransaction\DBTransactionInterface;
use DtmClient\Exception\InvalidArgumentException;
use DtmClient\Exception\RuntimeException;
use Hyperf\Contract\ConfigInterface;
use PDOException;

class DtmImp
{
    protected DBSpecialInterface $DBSpecial;

    protected DBTransactionInterface $dbTransaction;

    protected ?ConfigInterface $config;

    public function __construct(DBSpecialInterface $DBSpecial, DBTransactionInterface $dbTransaction, ?ConfigInterface $config = null)
    {
        $this->DBSpecial = $DBSpecial;
        $this->dbTransaction = $dbTransaction;
        $this->config = $config;
    }

    /**
     * Handle the callback of commit/rollback.
     */
    public function xaHandlePhase2(string $gid, string $branchId, string $op): bool
    {
        $xaId = $gid . '-' . $branchId;
        $sql = $this->DBSpecial->getXaSQL($op, $xaId);
        try {
            $this->dbTransaction->xaExec($sql);
        } catch (PDOException $exception) {
            // Repeat commit/rollback with the same id, report this error, ignore
            if (! str_contains($exception->getMessage(), 'XAER_NOTA') && ! str_contains($exception->getMessage(), 'does not exist')) {
                throw $exception;
            }
        }

        if ($op == Branch::BranchRollback) {
            // rollback insert a row after prepare. no-error means prepare has finished.
            $table = $this->getBarrierTableName();
            $this->dbTransaction->xaExecute(
                sprintf('INSERT IGNORE INTO %s (trans_type, gid, branch_id, op, barrier_id, reason) VALUES(?,?,?,?,?,?)', $table),
                [TransContext::getTransType(), $gid, $branchId, Operation::ACTION, '01', $op]
            );
        }

        return true;
    }

    /**
     * Public handler of LocalTransaction via http/grpc.
     * @throws RuntimeException
     * @throws PDOException
     */
    public function xaHandleLocalTrans(callable $callback): void
    {
        $xaId = TransContext::getGid() . '-' . TransContext::getBranchId();
        $this->dbTransaction->xaExec($this->DBSpecial->getXaSQL('start', $xaId));
        $ended = false;
        try {
            // prepare and rollback both insert a row
            $table = $this->getBarrierTableName();
            $sql = sprintf('INSERT IGNORE INTO %s (trans_type, gid, branch_id, op, barrier_id, reason) VALUES(?,?,?,?,?,?)', $table);
            $result = $this->dbTransaction->xaExecute($sql, [TransContext::getTransType(), TransContext::getGid(), TransContext::getBranchId(), Operation::ACTION, '01', Operation::ACTION]);
            if (! $result) {
                throw new RuntimeException($sql . ' execute error');
            }

            $callback();

            $this->dbTransaction->xaExec($this->DBSpecial->getXaSQL('end', $xaId));
            $ended = true;
            $this->dbTransaction->xaExec($this->DBSpecial->getXaSQL('prepare', $xaId));
        } catch (\Throwable $throwable) {
            if (! $ended) {
                try {
                    $this->dbTransaction->xaExec($this->DBSpecial->getXaSQL('end', $xaId));
                } catch (\Throwable) {
                    // 忽略 XA END 二次异常，继续尝试回滚
                }
            }
            try {
                $this->dbTransaction->xaExec($this->DBSpecial->getXaSQL('rollback', $xaId));
            } catch (\Throwable) {
                // 回滚失败时不覆盖原始异常
            }
            throw $throwable;
        } finally {
            // 释放 XA 独立连接避免 MySQL XA 死锁，不再立即新建闲置连接
            if (method_exists($this->dbTransaction, 'close')) {
                $this->dbTransaction->close();
            } else {
                $this->dbTransaction->reconnect();
            }
        }
    }

    public function initTransBase(string $gid, string $transType, string $branchId): void
    {
        TransContext::setGid($gid);
        TransContext::setBranchId($branchId);
        TransContext::setTransType($transType);
    }

    protected function getBarrierTableName(): string
    {
        $table = (string) ($this->config?->get('dtm.barrier.db.table', 'barrier') ?? 'barrier');
        if (! preg_match('/^[a-zA-Z0-9_\.]+$/', $table)) {
            throw new InvalidArgumentException(sprintf('Invalid barrier table name: %s', $table));
        }
        return $table;
    }
}
