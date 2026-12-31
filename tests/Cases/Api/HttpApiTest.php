<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClientTest\Cases\Api;

use DtmClient\Api\HttpApi;
use DtmClient\Api\RequestBranch;
use DtmClient\Constants\TransType;
use DtmClient\Exception\FailureException;
use DtmClient\Exception\OngoingException;
use DtmClient\Exception\OngingException;
use DtmClient\TransContext;
use DtmClientTest\Cases\AbstractTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Hyperf\Contract\ConfigInterface;
use Mockery;

/**
 * @internal
 * @coversNothing
 */
class HttpApiTest extends AbstractTestCase
{
    public function testHttpApiConstructor()
    {
        $this->assertInstanceOf(HttpApi::class, $this->createHttpApi([]));
    }

    public function testGenerateGid()
    {
        $httpApi = $this->createHttpApi([
            new Response(200, [], '{"dtm_result":"SUCCESS","gid":"22"}'),
        ]);
        $result = $httpApi->generateGid();
        $this->assertSame('22', $result);
    }

    public function testTransRequestBranchThrowsFailureExceptionOn409()
    {
        TransContext::init('gid-409', TransType::TCC, '');
        $httpApi = $this->createHttpApi([
            new Response(409, [], 'FAILURE'),
        ]);

        $rb = new RequestBranch();
        $rb->method = 'POST';
        $rb->url = 'http://127.0.0.1/try';
        $rb->branchId = '01';
        $rb->op = 'try';

        $this->expectException(FailureException::class);
        $httpApi->transRequestBranch($rb);
    }

    public function testTransRequestBranchThrowsOngoingExceptionOn425()
    {
        TransContext::init('gid-425', TransType::TCC, '');
        $httpApi = $this->createHttpApi([
            new Response(425, [], 'ONGOING'),
        ]);

        $rb = new RequestBranch();
        $rb->method = 'POST';
        $rb->url = 'http://127.0.0.1/try';
        $rb->branchId = '01';
        $rb->op = 'try';

        try {
            $httpApi->transRequestBranch($rb);
            $this->fail('Expected OngoingException');
        } catch (OngoingException $e) {
            $this->assertInstanceOf(OngingException::class, $e);
        }
    }

    public function testTransRequestBranchDoesNotDuplicateSchemeInDtmQuery()
    {
        TransContext::init('gid-scheme', TransType::TCC, '');
        $history = [];
        $httpApi = $this->createHttpApi(
            [new Response(200, [], '{"dtm_result":"SUCCESS"}')],
            'https://dtm.example.com',
            36789,
            $history
        );

        $rb = new RequestBranch();
        $rb->method = 'POST';
        $rb->url = 'http://127.0.0.1/try';
        $rb->branchId = '01';
        $rb->op = 'try';

        $httpApi->transRequestBranch($rb);
        parse_str($history[0]['request']->getUri()->getQuery(), $query);
        $this->assertSame('https://dtm.example.com:36789/api/dtmsvr', $query['dtm']);
    }

    public function testResultAvoidsFalsePositivesAndProtectsNonSeekableStream()
    {
        // 普通业务 JSON 包含 FAILURE/ONGOING 单词但不含 dtm_result 字段，不应误判
        $bizResp = new Response(200, [], json_encode(['code' => 0, 'remark' => 'no FAILURE, task ONGOING']));
        $this->assertTrue(\DtmClient\Constants\Result::isSuccess($bizResp));
        $this->assertFalse(\DtmClient\Constants\Result::isFailure($bizResp));
        $this->assertFalse(\DtmClient\Constants\Result::isOngoing($bizResp));

        // 425 ONGOING 不应被误判为 DUPLICATED
        $ongoingResp = new Response(425, [], 'ONGOING');
        $this->assertTrue(\DtmClient\Constants\Result::isOngoing($ongoingResp));
        $this->assertFalse(\DtmClient\Constants\Result::isErrDuplicated($ongoingResp));

        // 含 DUPLICATED 才判为重复
        $dupResp = new Response(425, [], 'DUPLICATED');
        $this->assertTrue(\DtmClient\Constants\Result::isErrDuplicated($dupResp));

        // 不可 seek 的响应流不被消费
        $stream = Mockery::mock(\Psr\Http\Message\StreamInterface::class);
        $stream->shouldReceive('isSeekable')->andReturn(false);
        $stream->shouldNotReceive('getContents');
        $nonSeekResp = Mockery::mock(\Psr\Http\Message\ResponseInterface::class);
        $nonSeekResp->shouldReceive('getStatusCode')->andReturn(200);
        $nonSeekResp->shouldReceive('getBody')->andReturn($stream);
        $this->assertTrue(\DtmClient\Constants\Result::isSuccess($nonSeekResp));
    }

    protected function createHttpApi(array $responses, string $server = '127.0.0.1', int $port = 36789, array &$history = []): HttpApi
    {
        $config = Mockery::mock(ConfigInterface::class);
        $config->shouldReceive('get')->with('dtm.server', '127.0.0.1')->andReturn($server);
        $config->shouldReceive('get')->with('dtm.port.http', 36789)->andReturn($port);

        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        return new HttpApi($client, $config);
    }
}
