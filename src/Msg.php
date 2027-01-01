<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClient;

use DtmClient\Api\ApiInterface;
use DtmClient\Api\RequestBranch;
use DtmClient\Constants\Branch;
use DtmClient\Constants\Protocol;
use DtmClient\Constants\TransType;
use DtmClient\Context\Context;
use DtmClient\Exception\FailureException;
use DtmClient\Exception\InvalidArgumentException;
use DtmClient\Exception\UnsupportedException;
use Google\Protobuf\GPBEmpty;
use Google\Protobuf\Internal\Message;

class Msg extends AbstractTransaction
{
    protected const DELAY = self::class . '.delay';

    protected Barrier $barrier;

    public function __construct(ApiInterface $api, Barrier $barrier)
    {
        $this->api = $api;
        $this->barrier = $barrier;
    }

    public function init(?string $gid = null)
    {
        if ($gid === null) {
            $gid = $this->generateGid();
        }
        Context::set(static::DELAY, 0);
        TransContext::init($gid, TransType::MSG, '');
    }

    public function addTopic(string $action, $payload): static
    {
        $action = sprintf('topic://%s', $action);
        return $this->add($action, $payload);
    }

    public function add(string $action, $payload): static
    {
        TransContext::addStep(['action' => $action]);
        switch ($this->api->getProtocol()) {
            case Protocol::HTTP:
            case Protocol::JSONRPC_HTTP:
                TransContext::addPayload([json_encode($payload)]);
                break;
            case Protocol::GRPC:
                if (! $payload instanceof Message) {
                    throw new InvalidArgumentException('$payload must be instance of Message');
                }
                TransContext::addBinPayload([$payload->serializeToString()]);
                break;
            default:
                throw new UnsupportedException('Unsupported protocol');
        }
        return $this;
    }

    public function setDelay(int $delay): static
    {
        Context::set(static::DELAY, max(0, $delay));
        return $this;
    }

    public function prepare(string $queryPrepared)
    {
        if ($queryPrepared !== '') {
            TransContext::setQueryPrepared($queryPrepared);
        }
        return $this->api->prepare(TransContext::toArray());
    }

    public function submit()
    {
        $this->buildCustomOptions();
        return $this->api->submit(TransContext::toArray());
    }

    public function doAndSubmitDB(string $queryPrepared, callable $businessCall)
    {
        $this->doAndSubmit($queryPrepared, fn () => $this->barrier->call($businessCall));
    }

    public function doAndSubmit(string $queryPrepared, callable $businessCall)
    {
        $this->barrier->barrierFrom(TransType::MSG, TransContext::getGid(), Branch::MsgDoBranch0, Branch::MsgDoOp);
        $this->prepare($queryPrepared);

        $businessError = null;
        $queryError = null;
        try {
            $businessCall($this->barrier);
        } catch (\Throwable $throwable) {
            $businessError = $throwable;
        }

        if ($businessError !== null && ! $businessError instanceof FailureException) {
            // 业务抛出非 FailureException 异常时，调用 queryPrepared 回查本地事务真实状态
            try {
                $this->queryPrepared($queryPrepared);
            } catch (\Throwable $throwable) {
                $queryError = $throwable;
            }
        }

        if ($businessError instanceof FailureException || $queryError instanceof FailureException) {
            try {
                $this->api->abort([
                    'gid' => TransContext::getGid(),
                    'trans_type' => TransType::MSG,
                ]);
            } catch (\Throwable) {
                // abort 失败由 DTM Server 定时回查兜底，避免覆盖原始业务异常
            }
        } elseif ($queryError === null) {
            try {
                $this->submit();
            } catch (\Throwable $submitError) {
                if ($businessError === null) {
                    throw $submitError;
                }
            }
        }

        if ($businessError !== null) {
            throw $businessError;
        }
    }

    public function subscribe(string $topic, string $url, string $remark = '')
    {
        $body['topic'] = $topic;
        $body['url'] = $url;
        $body['remark'] = $remark;
        return $this->api->subscribe($body);
    }

    protected function buildCustomOptions(): void
    {
        $delay = (int) Context::get(static::DELAY, 0);
        if ($delay > 0) {
            TransContext::setCustomData(json_encode(['delay' => $delay]));
        }
    }

    protected function queryPrepared(string $queryPrepared)
    {
        $requestBranch = new RequestBranch();
        $requestBranch->method = 'GET';
        $requestBranch->branchId = TransContext::getBranchId();
        $requestBranch->op = TransContext::getOp();
        $requestBranch->url = $queryPrepared;
        $requestBranch->branchHeaders = TransContext::getBranchHeaders();
        $requestBranch->grpcArgument = new GPBEmpty();

        return $this->api->transRequestBranch($requestBranch);
    }
}
