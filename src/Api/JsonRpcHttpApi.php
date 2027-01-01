<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClient\Api;

use DtmClient\Constants\Protocol;
use DtmClient\Constants\Result;
use DtmClient\Constants\TransType;
use DtmClient\Exception\FailureException;
use DtmClient\Exception\GenerateException;
use DtmClient\Exception\OngingException;
use DtmClient\Exception\RequestException;
use DtmClient\Exception\UnsupportedException;
use DtmClient\JsonRpc\DtmPathGenerator;
use DtmClient\JsonRpc\JsonRpcClientManager;
use DtmClient\TransContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\IdGeneratorInterface;
use Hyperf\RpcClient\AbstractServiceClient;
use Hyperf\RpcClient\Client;
use Psr\Container\ContainerInterface;

class JsonRpcHttpApi extends AbstractServiceClient implements ApiInterface
{
    protected ConfigInterface $config;

    protected JsonRpcClientManager $jsonRpcClientManager;

    public function __construct(ContainerInterface $container, DtmPathGenerator $pathGenerator, JsonRpcClientManager $jsonRpcClientManager)
    {
        parent::__construct($container);
        // Compatible with hyperf2.2 and hyperf3.0
        $this->serviceName = 'dtmserver';
        $this->protocol = 'jsonrpc-http';
        $this->pathGenerator = $pathGenerator;
        $this->config = $container->get(ConfigInterface::class);
        $this->jsonRpcClientManager = $jsonRpcClientManager;
    }

    public function getProtocol(): string
    {
        return Protocol::JSONRPC_HTTP;
    }

    public function generateGid(): string
    {
        $res = $this->__request('newGid', []);
        if (! is_array($res) || empty($res['gid'])) {
            throw new GenerateException('Failed to generate gid via JSON-RPC');
        }
        return (string) $res['gid'];
    }

    public function prepare(array $body)
    {
        return $this->__request('prepare', $body);
    }

    public function submit(array $body)
    {
        return $this->__request('submit', $body);
    }

    public function abort(array $body)
    {
        return $this->__request('abort', $body);
    }

    public function registerBranch(array $body)
    {
        return $this->__request('registerBranch', $body);
    }

    public function query(array $body)
    {
        throw new UnsupportedException('Unsupported Query operation');
    }

    public function queryAll(array $body)
    {
        throw new UnsupportedException('Unsupported Query operation');
    }

    public function subscribe(array $body)
    {
        throw new UnsupportedException('Unsupported Query operation');
    }

    public function getClient(): Client
    {
        return $this->client;
    }

    public function setClient(Client $client): static
    {
        $this->client = $client;
        return $this;
    }

    public function transRequestBranch(RequestBranch $requestBranch)
    {
        [$serviceName, $method] = $this->parseServiceNameAndMethod($requestBranch->url);
        $options = [
            'dtm' => $this->getServiceName(),
            'gid' => TransContext::getGid(),
            'branch_id' => $requestBranch->branchId,
            'trans_type' => TransContext::getTransType(),
            'op' => $requestBranch->op,
            'body' => $requestBranch->body,
        ];

        if (TransContext::getTransType() == TransType::XA) {
            $options['phase2_url'] = $requestBranch->phase2Url;
        }

        $response = $this->jsonRpcClientManager->getClient($serviceName)->send($method, $options);
        $this->assertJsonRpcResponse($response);

        return $response['result'] ?? null;
    }

    protected function __request(string $method, array $params, ?string $id = null)
    {
        if (! $id && $this->idGenerator instanceof IdGeneratorInterface) {
            $id = $this->idGenerator->generate();
        }
        $response = $this->client->send($this->__generateData($method, $params, $id));
        if (! is_array($response)) {
            throw new RequestException('Invalid JSON-RPC response.');
        }
        $response = $this->checkRequestIdAndTryAgain($response, $id);
        $this->assertJsonRpcResponse($response);

        return $response['result'] ?? null;
    }

    protected function assertJsonRpcResponse(mixed $response): void
    {
        if (! is_array($response)) {
            throw new RequestException('Invalid JSON-RPC response.');
        }
        if (Result::isOngoing($response)) {
            throw new OngingException();
        }
        if (Result::isFailure($response)) {
            throw new FailureException();
        }
        if (! Result::isSuccess($response)) {
            $message = (string) ($response['error']['message'] ?? 'JsonRpc request failed');
            $code = (int) ($response['error']['code'] ?? 0);
            throw new RequestException($message, $code);
        }
    }

    protected function parseServiceNameAndMethod(string $url): array
    {
        $path = explode('.', $url);
        $serviceName = $path[0];
        array_shift($path);
        $method = implode('.', $path);
        return [$serviceName, $method];
    }
}
