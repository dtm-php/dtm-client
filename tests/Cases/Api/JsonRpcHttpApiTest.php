<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClientTest\Cases\Api;

use DtmClient\Api\JsonRpcHttpApi;
use DtmClient\Constants\Result;
use DtmClient\Exception\FailureException;
use DtmClient\Exception\OngoingException;
use DtmClient\Exception\RequestException;
use DtmClientTest\Cases\AbstractTestCase;
use Hyperf\Rpc\Contract\DataFormatterInterface;
use Hyperf\Rpc\Contract\PathGeneratorInterface;
use Hyperf\RpcClient\Client;
use Mockery;
use ReflectionProperty;

class JsonRpcHttpApiTest extends AbstractTestCase
{
    public function testGlobalCallThrowsRequestExceptionWhenErrorAndNullResultBothPresent()
    {
        $api = $this->createJsonRpcHttpApi([
            'jsonrpc' => '2.0',
            'id' => '2',
            'result' => null,
            'error' => [
                'code' => -32603,
                'message' => 'no TransGlobal with gid: no-such-gid found',
            ],
        ]);

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('no TransGlobal with gid: no-such-gid found');
        $api->abort(['gid' => 'no-such-gid', 'trans_type' => 'tcc']);
    }

    public function testGlobalCallMapsJrpcFailureAndOngoingCodes()
    {
        $apiFail = $this->createJsonRpcHttpApi([
            'jsonrpc' => '2.0',
            'id' => '1',
            'result' => null,
            'error' => ['code' => Result::JRPC_CODE_FAILURE, 'message' => 'FAILURE'],
        ]);
        try {
            $apiFail->submit(['gid' => 'g1']);
            $this->fail('Expected FailureException');
        } catch (FailureException) {
            $this->assertTrue(true);
        }

        $apiOngoing = $this->createJsonRpcHttpApi([
            'jsonrpc' => '2.0',
            'id' => '1',
            'result' => null,
            'error' => ['code' => Result::JRPC_CODE_ONGOING, 'message' => 'ONGOING'],
        ]);
        $this->expectException(OngoingException::class);
        $apiOngoing->submit(['gid' => 'g2']);
    }

    public function testGenerateGidSucceedsWithValidEnvelope()
    {
        $api = $this->createJsonRpcHttpApi([
            'jsonrpc' => '2.0',
            'id' => '1',
            'result' => ['gid' => 'jrpc-gid-001', 'dtm_result' => 'SUCCESS'],
            'error' => null,
        ]);
        $this->assertSame('jrpc-gid-001', $api->generateGid());
    }

    protected function createJsonRpcHttpApi(array $mockResponse): JsonRpcHttpApi
    {
        $ref = new \ReflectionClass(JsonRpcHttpApi::class);
        /** @var JsonRpcHttpApi $api */
        $api = $ref->newInstanceWithoutConstructor();

        $client = Mockery::mock(Client::class);
        $client->shouldReceive('send')->once()->andReturn($mockResponse);

        $formatter = Mockery::mock(DataFormatterInterface::class);
        $formatter->shouldReceive('formatRequest')->once()->andReturn([]);

        $pathGenerator = Mockery::mock(PathGeneratorInterface::class);
        $pathGenerator->shouldReceive('generate')->once()->andReturnUsing(fn ($s, $m) => $m);

        $config = Mockery::mock(\Hyperf\Contract\ConfigInterface::class);
        $config->shouldReceive('get')->with('app_name')->andReturn('test-app');

        $idGenerator = Mockery::mock(\Hyperf\Contract\IdGeneratorInterface::class);
        $idGenerator->shouldReceive('generate')->andReturn((string) ($mockResponse['id'] ?? '1'));

        foreach ([
            'serviceName' => 'dtmserver',
            'client' => $client,
            'dataFormatter' => $formatter,
            'pathGenerator' => $pathGenerator,
            'config' => $config,
            'idGenerator' => $idGenerator,
        ] as $prop => $value) {
            $rp = new ReflectionProperty($api, $prop);
            $rp->setAccessible(true);
            $rp->setValue($api, $value);
        }

        return $api;
    }
}
