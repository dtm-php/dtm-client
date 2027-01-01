<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClient;

use DtmClient\Context\Context;
use DtmClient\Util\Str;

/**
 * All properties in this class are read-only.
 * All properties data will be stored in the coroutine context.
 */
class TransContext extends Context
{
    use TransOption;

    private const TRANS_STATE_KEYS = [
        'dtm',
        'steps',
        'payloads',
        'binPayloads',
        'subBranchId',
        'barrierId',
        'customData',
        'queryPrepared',
        'op',
        'phase2_url',
        'rollbackReason',
    ];

    private const TRANS_OPTION_KEYS = [
        'waitResult',
        'timeoutToFail',
        'requestTimeout',
        'retryInterval',
        'retryLimit',
        'passthroughHeaders',
        'branchHeaders',
    ];

    public static function toArray(): array
    {
        $data = self::getContainer();
        $array = [];
        foreach ($data as $key => $value) {
            if (str_starts_with($key, TransContext::class . '.')) {
                $array[Str::snake(str_replace(TransContext::class . '.', '', $key))] = $value;
            }
        }
        return $array;
    }

    /**
     * 重置当前协程内上一次事务的执行态字段，保留调用前预设的 TransOption（如 branchHeaders/waitResult）。
     */
    public static function resetTransState(): void
    {
        foreach (self::TRANS_STATE_KEYS as $key) {
            static::destroy(static::class . '.' . $key);
        }
    }

    /**
     * 重置当前协程内全部 TransOption 选项字段，避免同协程后续事务继承前序选项。
     */
    public static function resetOptions(): void
    {
        foreach (self::TRANS_OPTION_KEYS as $key) {
            static::destroy(static::class . '.' . $key);
        }
    }

    /**
     * 清空当前协程内全部 TransContext 字段（包含 TransOption）。
     */
    public static function reset(): void
    {
        $data = self::getContainer();
        foreach (array_keys((array) $data) as $key) {
            if (is_string($key) && str_starts_with($key, TransContext::class . '.')) {
                static::destroy($key);
            }
        }
    }

    public static function init(string $gid, string $transType, string $branchId)
    {
        static::resetTransState();
        static::setGid($gid);
        static::setTransType($transType);
        static::setBranchId($branchId);
    }

    public static function getGid(): string
    {
        return static::get(static::class . '.gid', '');
    }

    public static function setGid(string $gid)
    {
        static::set(static::class . '.gid', $gid);
    }

    public static function getPhase2URL(): ?string
    {
        return static::get(static::class . '.phase2_url', '');
    }

    public static function setPhase2URL(?string $phase2URL)
    {
        static::set(static::class . '.phase2_url', $phase2URL);
    }

    public static function getTransType(): string
    {
        return static::get(static::class . '.transType', '');
    }

    public static function setTransType(string $transType)
    {
        static::set(static::class . '.transType', $transType);
    }

    public static function getDtm(): ?string
    {
        return static::get(static::class . '.dtm');
    }

    public static function setDtm(?string $dtm)
    {
        static::set(static::class . '.dtm', $dtm);
    }

    public static function getCustomData(): ?string
    {
        return static::get(static::class . '.customData');
    }

    public static function setCustomData(string $customData)
    {
        static::set(static::class . '.customData', $customData);
    }

    public static function getRollbackReason(): ?string
    {
        return static::get(static::class . '.rollbackReason');
    }

    public static function setRollbackReason(string $rollbackReason)
    {
        static::set(static::class . '.rollbackReason', $rollbackReason);
    }

    public static function getSteps(): array
    {
        return static::get(static::class . '.steps') ?? [];
    }

    public static function setSteps(array $steps)
    {
        static::set(static::class . '.steps', $steps);
    }

    public static function addStep(array $step)
    {
        static::setSteps(array_merge(static::getSteps(), [$step]));
    }

    public static function getPayloads(): array
    {
        return static::get(static::class . '.payloads') ?? [];
    }

    public static function setPayloads(array $payloads)
    {
        static::set(static::class . '.payloads', $payloads);
    }

    public static function addPayload(array $payload)
    {
        static::setPayloads(array_merge(static::getPayloads(), $payload));
    }

    public static function getBinPayloads(): array
    {
        return static::get(static::class . '.binPayloads') ?? [];
    }

    public static function setBinPayloads(array $binPayLoads)
    {
        static::set(static::class . '.binPayloads', $binPayLoads);
    }

    public static function addBinPayload(array $binPayLoad)
    {
        static::setBinPayloads(array_merge(static::getBinPayloads(), $binPayLoad));
    }

    public static function getBranchId(): string
    {
        return static::get(static::class . '.branchId', '');
    }

    public static function setBranchId(string $branchId)
    {
        static::set(static::class . '.branchId', $branchId);
    }

    public static function getSubBranchId(): int
    {
        return static::get(static::class . '.subBranchId', 0);
    }

    public static function setSubBranchId(int $subBranchId)
    {
        static::set(static::class . '.subBranchId', $subBranchId);
    }

    public static function getOp(): string
    {
        return static::get(static::class . '.op', '');
    }

    public static function setOp(string $op)
    {
        static::set(static::class . '.op', $op);
    }

    public static function getQueryPrepared(): string
    {
        return static::get(static::class . '.queryPrepared', '');
    }

    public static function setQueryPrepared(string $queryPrepared)
    {
        static::set(static::class . '.queryPrepared', $queryPrepared);
    }

    public static function setBarrierId(int $barrierId)
    {
        static::set(static::class . '.barrierId', $barrierId);
    }

    public static function getBarrierId(): int
    {
        return static::get(static::class . '.barrierId', 0);
    }
}
