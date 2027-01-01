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
use DtmClient\Constants\Operation;
use DtmClient\Constants\Protocol;
use DtmClient\Constants\TransType;
use DtmClient\Exception\InvalidArgumentException;
use DtmClient\Exception\UnsupportedException;
use Google\Protobuf\Internal\Message;
use Psr\Http\Message\ResponseInterface;

class TCC extends AbstractTransaction
{
    protected BranchIdGeneratorInterface $branchIdGenerator;

    public function __construct(ApiInterface $api, BranchIdGeneratorInterface $branchIdGenerate)
    {
        $this->api = $api;
        $this->branchIdGenerator = $branchIdGenerate;
    }

    public function init(?string $gid = null)
    {
        if ($gid === null) {
            $gid = $this->generateGid();
        }
        TransContext::init($gid, TransType::TCC, '');
    }

    public function globalTransaction(callable $callback, ?string $gid = null)
    {
        $this->init($gid);
        $this->api->prepare(TransContext::toArray());
        try {
            $callback($this);
        } catch (\Throwable $throwable) {
            TransContext::setRollbackReason($throwable->getMessage());
            try {
                $this->api->abort(TransContext::toArray());
            } catch (\Throwable) {
                // abort 失败由 DTM Server 超时回滚兜底，避免覆盖业务原始异常
            }
            throw $throwable;
        }
        $this->api->submit(TransContext::toArray());
    }

    /**
     * @param array|Message $body
     * @return array|ResponseInterface
     */
    public function callBranch($body, string $tryUrl, string $confirmUrl, string $cancelUrl)
    {
        $branchId = $this->branchIdGenerator->generateSubBranchId();
        switch ($this->api->getProtocol()) {
            case Protocol::JSONRPC_HTTP:
            case Protocol::HTTP:
                $this->api->registerBranch([
                    'data' => json_encode($body),
                    'branch_id' => $branchId,
                    'confirm' => $confirmUrl,
                    'cancel' => $cancelUrl,
                    'gid' => TransContext::getGid(),
                    'trans_type' => TransType::TCC,
                ]);

                $branchRequest = new RequestBranch();
                $branchRequest->method = 'POST';
                $branchRequest->url = $tryUrl;
                $branchRequest->branchId = $branchId;
                $branchRequest->op = Operation::TRY;
                $branchRequest->body = $body;
                $branchRequest->branchHeaders = TransContext::getBranchHeaders();
                return $this->api->transRequestBranch($branchRequest);
            case Protocol::GRPC:
                if (! $body instanceof Message) {
                    throw new InvalidArgumentException('$body must be instance of Message');
                }
                $formatBody = [
                    'Gid' => TransContext::getGid(),
                    'TransType' => TransType::TCC,
                    'BranchID' => $branchId,
                    'BusiPayload' => $body->serializeToString(),
                    'Data' => ['confirm' => $confirmUrl, 'cancel' => $cancelUrl],
                ];
                $this->api->registerBranch($formatBody);
                $branchRequest = new RequestBranch();
                $branchRequest->grpcArgument = $body;
                $branchRequest->url = $tryUrl;
                $branchRequest->grpcMetadata = array_merge(TransContext::getBranchHeaders(), [
                    'dtm-gid' => $formatBody['Gid'],
                    'dtm-trans_type' => $formatBody['TransType'],
                    'dtm-branch_id' => $formatBody['BranchID'],
                    'dtm-op' => Operation::TRY,
                    'dtm-dtm' => TransContext::getDtm(),
                ]);
                return $this->api->transRequestBranch($branchRequest);
            default:
                throw new UnsupportedException('Unsupported protocol');
        }
    }
}
