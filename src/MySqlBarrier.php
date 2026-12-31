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
use DtmClient\Constants\Result;
use DtmClient\Constants\TransType;
use DtmClient\DbTransaction\DBTransactionInterface;
use DtmClient\Exception\DuplicatedException;
use DtmClient\Exception\FailureException;
use DtmClient\Exception\InvalidArgumentException;
use DtmClient\Exception\OngingException;
use Hyperf\Contract\ConfigInterface;
use Psr\Http\Message\ResponseInterface;

class MySqlBarrier implements BarrierInterface
{
    protected DBTransactionInterface $DBTransaction;

    protected ?ConfigInterface $config;

    public function __construct(DBTransactionInterface $DBTransaction, ?ConfigInterface $config = null)
    {
        $this->DBTransaction = $DBTransaction;
        $this->config = $config;
    }

    public function call(callable $businessCall): bool
    {
        $gid = TransContext::getGid();
        $branchId = TransContext::getBranchId();
        $transType = TransContext::getTransType();
        $op = TransContext::getOp();

        $barrierID = TransContext::getBarrierId() + 1;
        TransContext::setBarrierId($barrierID);

        $bid = sprintf('%02d', $barrierID);

        $originOP = [
            Branch::BranchCancel => Branch::BranchTry,
            Branch::BranchCompensate => Branch::BranchAction,
            Branch::BranchRollback => Branch::BranchAction,
        ][$op] ?? '';

        $this->DBTransaction->beginTransaction();

        try {
            $originAffected = $this->insertBarrier($transType, $gid, $branchId, $originOP, $bid, $op);
            $currentAffected = $this->insertBarrier($transType, $gid, $branchId, $op, $bid, $op);
            // for msg's DoAndSubmit, repeated insert should be rejected.
            if ($op == TransType::MSG && $currentAffected == 0) {
                throw new DuplicatedException();
            }

            if (
                ($op == Operation::BRANCH_CANCEL || $op == Operation::BRANCH_COMPENSATE || $op == Operation::ROLLBACK) && $originAffected > 0 // null compensate
                || $currentAffected == 0 // repeated request or dangled request
            ) {
                $this->DBTransaction->commit();
                return true;
            }

            $response = $businessCall();
            if ($response instanceof ResponseInterface) {
                if (Result::isOngoing($response)) {
                    throw new OngingException();
                }
                if (Result::isFailure($response) || $response->getStatusCode() !== Result::SUCCESS_STATUS) {
                    throw new FailureException();
                }
            }

            $this->DBTransaction->commit();

            return false;
        } catch (\Throwable $throwable) {
            $this->DBTransaction->rollback();
            throw $throwable;
        }
    }

    public function queryPrepared(string $transType, string $gid): bool
    {
        $table = $this->getBarrierTableName();
        $this->DBTransaction->execute(
            sprintf('INSERT IGNORE INTO %s (trans_type, gid, branch_id, op, barrier_id, reason) values(?,?,?,?,?,?)', $table),
            [$transType, $gid, Branch::MsgDoBranch0, Branch::MsgDoOp, Branch::MsgDoBarrier1, Operation::ROLLBACK]
        );

        $rows = $this->DBTransaction->query(
            sprintf('select reason from %s where gid=? and branch_id=? and op=? and barrier_id=? limit 1', $table),
            [$gid, Branch::MsgDoBranch0, Branch::MsgDoOp, Branch::MsgDoBarrier1]
        );

        $reason = is_array($rows) && isset($rows[0]) ? $this->extractReason($rows[0]) : null;
        if ($reason === null || $reason === Operation::ROLLBACK) {
            throw new FailureException();
        }
        return true;
    }

    protected function insertBarrier(string $transType, string $gid, string $branchId, string $op, string $barrierID, string $reason): int
    {
        if (empty($op)) {
            return 0;
        }

        $table = $this->getBarrierTableName();
        return $this->DBTransaction->execute(
            sprintf('INSERT IGNORE INTO %s (trans_type, gid, branch_id, op, barrier_id, reason) values(?,?,?,?,?,?)', $table),
            [$transType, $gid, $branchId, $op, $barrierID, $reason]
        );
    }

    protected function getBarrierTableName(): string
    {
        $table = (string) ($this->config?->get('dtm.barrier.db.table', 'barrier') ?? 'barrier');
        if (! preg_match('/^[a-zA-Z0-9_\.]+$/', $table)) {
            throw new InvalidArgumentException(sprintf('Invalid barrier table name: %s', $table));
        }
        return $table;
    }

    protected function extractReason(mixed $row): ?string
    {
        if (is_array($row)) {
            return isset($row['reason']) ? (string) $row['reason'] : null;
        }
        if (is_object($row) && isset($row->reason)) {
            return (string) $row->reason;
        }
        return null;
    }
}
