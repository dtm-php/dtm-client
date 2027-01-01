<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClient\Api;

use DtmClient\Constants\Operation;
use DtmClient\Constants\Protocol;
use DtmClient\Constants\Result;
use DtmClient\Exception\FailureException;
use DtmClient\Exception\OngingException;
use DtmClient\Exception\RequestException;
use DtmClient\Exception\UnsupportedException;
use DtmClient\Grpc\GrpcClient;
use DtmClient\Grpc\GrpcClientManager;
use DtmClient\Grpc\Message\DtmBranchRequest;
use DtmClient\Grpc\Message\DtmRequest;
use DtmClient\Grpc\Message\DtmTransOptions;
use Google\Protobuf\Internal\Message;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Grpc\StatusCode;

class GrpcApi implements ApiInterface
{
    protected ConfigInterface $config;

    protected GrpcClientManager $grpcClientManager;

    public function __construct(ConfigInterface $config, GrpcClientManager $grpcClientManager)
    {
        $this->config = $config;
        $this->grpcClientManager = $grpcClientManager;
    }

    public function getProtocol(): string
    {
        return Protocol::GRPC;
    }

    public function generateGid(): string
    {
        $gidReply = $this->getDtmClient()->newGid();
        return $gidReply->getGid();
    }

    public function prepare(array $body)
    {
        $dtmRequest = $this->transferToRequest($body);
        $this->getDtmClient()->transCallDtm($dtmRequest, Operation::PREPARE);
    }

    public function submit(array $body)
    {
        $dtmRequest = $this->transferToRequest($body);
        $this->getDtmClient()->transCallDtm($dtmRequest, Operation::SUBMIT);
    }

    public function abort(array $body)
    {
        $dtmRequest = $this->transferToRequest($body);
        $this->getDtmClient()->transCallDtm($dtmRequest, Operation::ABORT);
    }

    public function registerBranch(array $body)
    {
        $dtmRequest = new DtmBranchRequest($body);
        $this->getDtmClient()->transCallDtm($dtmRequest, Operation::REGISTER_BRANCH);
    }

    public function query(array $body)
    {
        throw new UnsupportedException('Unsupported Query operation');
    }

    public function queryAll(array $body)
    {
        throw new UnsupportedException('Unsupported QueryAll operation');
    }

    public function subscribe(array $body)
    {
        throw new UnsupportedException('Unsupported QueryAll operation');
    }

    public function transRequestBranch(RequestBranch $requestBranch)
    {
        [$hostname, $method] = $this->parseHostnameAndMethod($requestBranch->url);
        $client = $this->grpcClientManager->getClient($hostname);

        [$reply, $status, $response] = $client->invoke($method, $requestBranch->grpcArgument, $requestBranch->grpcDeserialize, $requestBranch->grpcMetadata, $requestBranch->grpcOptions);

        // 对齐官方 dtmgrpc：FailedPrecondition(9) 为 ONGOING，Aborted(10) 为 FAILURE（旧版 Aborted + ONGOING 消息为 ONGOING）
        // 同时向下兼容旧 PHP 客户端可能返回的 425 / 409
        if ($status === StatusCode::FAILED_PRECONDITION || $status === Result::ONGOING_STATUS) {
            throw new OngingException();
        }
        if ($status === StatusCode::ABORTED) {
            if (is_string($reply) && str_contains($reply, Result::ONGOING)) {
                throw new OngingException();
            }
            throw new FailureException();
        }
        if ($status === Result::FAILURE_STATUS) {
            throw new FailureException();
        }
        if ($status !== Result::OK_STATUS) {
            $message = $reply instanceof Message ? $reply->serializeToString() : (string) $reply;
            throw new RequestException($message, $status);
        }

        return [$reply, $status, $response];
    }

    protected function transferToRequest(array $body): DtmRequest
    {
        $request = new DtmRequest();
        isset($body['gid']) && $request->setGid($body['gid']);
        isset($body['trans_type']) && $request->setTransType($body['trans_type']);
        isset($body['custom_data']) && $request->setCustomedData($body['custom_data']);
        isset($body['bin_payloads']) && $request->setBinPayloads($body['bin_payloads']);
        isset($body['query_prepared']) && $request->setQueryPrepared($body['query_prepared']);
        isset($body['steps']) && $request->setSteps(json_encode($body['steps']));
        isset($body['rollback_reason']) && $request->setRollbackReason((string) $body['rollback_reason']);
        $dtmTransOptions = $this->transferToTransOptions($body);
        $dtmTransOptions && $request->setTransOptions($dtmTransOptions);
        return $request;
    }

    protected function transferToTransOptions(array $body): ?DtmTransOptions
    {
        if (
            ! isset($body['wait_result'])
            && ! isset($body['timeout_to_fail'])
            && ! isset($body['retry_interval'])
            && ! isset($body['passthrough_headers'])
            && ! isset($body['branch_headers'])
            && ! isset($body['request_timeout'])
            && ! isset($body['retry_limit'])
        ) {
            return null;
        }
        $request = new DtmTransOptions();
        isset($body['wait_result']) && $request->setWaitResult($body['wait_result']);
        isset($body['timeout_to_fail']) && $request->setTimeoutToFail($body['timeout_to_fail']);
        isset($body['retry_interval']) && $request->setRetryInterval($body['retry_interval']);
        isset($body['passthrough_headers']) && $request->setPassthroughHeaders($body['passthrough_headers']);
        isset($body['branch_headers']) && $request->setBranchHeaders($body['branch_headers']);
        isset($body['request_timeout']) && $request->setRequestTimeout($body['request_timeout']);
        isset($body['retry_limit']) && $request->setRetryLimit($body['retry_limit']);
        return $request;
    }

    protected function parseHostnameAndMethod(string $url): array
    {
        $path = explode('/', $url);
        $hostname = $path[0];
        array_shift($path);
        $method = implode('/', $path);
        return [$hostname, $method];
    }

    protected function getDtmClient(): GrpcClient
    {
        $server = $this->config->get('dtm.server', '127.0.0.1');
        $port = $this->config->get('dtm.port.grpc', 36790);
        $hostname = $server . ':' . $port;
        return $this->grpcClientManager->getClient($hostname);
    }
}
