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
use DtmClient\Constants\TransType;
use DtmClient\Exception\FailureException;
use DtmClient\Exception\GenerateException;
use DtmClient\Exception\OngingException;
use DtmClient\Exception\RequestException;
use DtmClient\TransContext;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Hyperf\Contract\ConfigInterface;

class HttpApi implements ApiInterface
{
    protected Client $client;

    protected ConfigInterface $config;

    public function __construct(Client $client, ConfigInterface $config)
    {
        $this->client = $client;
        $this->config = $config;
    }

    public function getProtocol(): string
    {
        return Protocol::HTTP;
    }

    public function getProtocolHead(): string
    {
        return $this->getProtocol() . '://';
    }

    public function generateGid(): string
    {
        $url = '/api/dtmsvr/newGid';
        try {
            $response = $this->client->get($url, [
                RequestOptions::HTTP_ERRORS => false,
            ]);
        } catch (GuzzleException $exception) {
            throw new RequestException($exception->getMessage(), $exception->getCode(), $exception);
        }
        $body = $response->getBody()->getContents();
        $responseContent = json_decode($body, true);
        if (! is_array($responseContent) || ($responseContent['dtm_result'] ?? '') !== Result::SUCCESS || empty($responseContent['gid'])) {
            throw new GenerateException($responseContent['message'] ?? $body);
        }
        return (string) $responseContent['gid'];
    }

    public function prepare(array $body)
    {
        return $this->transCallDtm('POST', $body, Operation::PREPARE);
    }

    public function submit(array $body)
    {
        return $this->transCallDtm('POST', $body, Operation::SUBMIT);
    }

    public function abort(array $body)
    {
        return $this->transCallDtm('POST', $body, Operation::ABORT);
    }

    public function registerBranch(array $body)
    {
        return $this->transCallDtm('POST', $body, Operation::REGISTER_BRANCH);
    }

    public function query(array $body)
    {
        return $this->transQuery($body, Operation::QUERY);
    }

    public function queryAll(array $body)
    {
        return $this->transQuery($body, Operation::QUERY_ALL);
    }

    public function subscribe(array $body)
    {
        return $this->transQuery($body, Operation::SUBSCRIBE);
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
        $dtm = $this->buildDtmBaseUrl() . '/api/dtmsvr';
        $options = [
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::QUERY => [
                'dtm' => $dtm,
                'gid' => TransContext::getGid(),
                'branch_id' => $requestBranch->branchId,
                'trans_type' => TransContext::getTransType(),
                'op' => $requestBranch->op,
            ],
            RequestOptions::JSON => $requestBranch->body,
            RequestOptions::HEADERS => $requestBranch->branchHeaders,
        ];

        if (TransContext::getTransType() == TransType::XA) {
            $options[RequestOptions::QUERY]['phase2_url'] = $requestBranch->phase2Url;
        }

        try {
            $response = $this->client->request($requestBranch->method, $requestBranch->url, $options);
        } catch (GuzzleException $exception) {
            throw new RequestException($exception->getMessage(), $exception->getCode(), $exception);
        }

        if (Result::isOngoing($response)) {
            throw new OngingException();
        }
        if (Result::isFailure($response)) {
            throw new FailureException();
        }
        if (! Result::isSuccess($response)) {
            $message = (string) $response->getBody() ?: $response->getReasonPhrase();
            throw new RequestException($message, $response->getStatusCode());
        }

        return $response;
    }

    /**
     * @throws \DtmClient\Exception\RequestException
     */
    protected function transCallDtm(string $method, array $body, string $operation, array $query = [])
    {
        try {
            $url = sprintf('/api/dtmsvr/%s', $operation);
            $options = [
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::JSON => $body,
                RequestOptions::QUERY => $query,
            ];
            $requestTimeout = $body['request_timeout'] ?? null;
            if (is_int($requestTimeout) && $requestTimeout > 0) {
                $options[RequestOptions::TIMEOUT] = $requestTimeout;
            }
            $response = $this->getClient()->request($method, $url, $options);
            if (! Result::isSuccess($response)) {
                $message = (string) $response->getBody() ?: $response->getReasonPhrase();
                throw new RequestException($message, $response->getStatusCode());
            }
        } catch (GuzzleException $exception) {
            throw new RequestException($exception->getMessage(), $exception->getCode(), $exception);
        }
        return $response;
    }

    protected function transQuery(array $query, string $operation)
    {
        try {
            $url = sprintf('/api/dtmsvr/%s', $operation);
            $response = $this->getClient()->get($url, [
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::QUERY => $query,
            ]);
            if (! Result::isSuccess($response)) {
                $message = (string) $response->getBody() ?: $response->getReasonPhrase();
                throw new RequestException($message, $response->getStatusCode());
            }
        } catch (GuzzleException $exception) {
            throw new RequestException($exception->getMessage(), $exception->getCode(), $exception);
        }

        return $response;
    }

    public static function buildBaseUri(string $server, mixed $port, string $defaultScheme = Protocol::HTTP): string
    {
        $server = rtrim($server, '/');
        if (! str_starts_with($server, 'http://') && ! str_starts_with($server, 'https://')) {
            $server = $defaultScheme . '://' . $server;
        }
        if (empty($port)) {
            return $server;
        }
        $parsed = parse_url($server);
        if (! is_array($parsed) || ! isset($parsed['host']) || isset($parsed['port'])) {
            return $server;
        }
        $scheme = $parsed['scheme'] ?? $defaultScheme;
        $userInfo = isset($parsed['user']) ? $parsed['user'] . (isset($parsed['pass']) ? ':' . $parsed['pass'] : '') . '@' : '';
        $path = $parsed['path'] ?? '';
        $query = isset($parsed['query']) ? '?' . $parsed['query'] : '';
        return sprintf('%s://%s%s:%s%s%s', $scheme, $userInfo, $parsed['host'], $port, $path, $query);
    }

    protected function buildDtmBaseUrl(): string
    {
        return static::buildBaseUri(
            (string) $this->config->get('dtm.server', '127.0.0.1'),
            $this->config->get('dtm.port.http', 36789),
            $this->getProtocol()
        );
    }
}
