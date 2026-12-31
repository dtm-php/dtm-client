<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClientTest\Cases;

use DtmClient\Api\ApiInterface;
use DtmClient\Barrier;
use DtmClient\Constants\Protocol;
use DtmClient\Constants\TransType;
use DtmClient\Exception\FailureException;
use DtmClient\Exception\RequestException;
use DtmClient\Grpc\Message\DtmRequest;
use DtmClient\Msg;
use DtmClient\TransContext;
use RuntimeException;

class MsgTest extends AbstractTestCase
{
    public function testInit()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);

        $api->shouldReceive('generateGid')->andReturn('GidStub');

        $msg = new Msg($api, $barrier);
        $msg->init();
        $this->assertSame('GidStub', TransContext::getGid());
        $this->assertSame(TransType::MSG, TransContext::getTransType());
        $this->assertSame('', TransContext::getBranchId());

        $msg->init('test');
        $this->assertSame('test', TransContext::getGid());
    }

    public function testAddUseHttpProtocol()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);

        $api->shouldReceive('getProtocol')->andReturn(Protocol::HTTP);

        $msg = new Msg($api, $barrier);
        $msg->init('gid-http');
        $payload = ['payload' => 'value'];
        $msg->add('testAction1', $payload)->add('testAction2', $payload);

        $this->assertSame([json_encode($payload), json_encode($payload)], TransContext::getPayloads());
        $this->assertSame([['action' => 'testAction1'], ['action' => 'testAction2']], TransContext::getSteps());
    }

    public function testAddUseJsonRpcHttpProtocol()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);

        $api->shouldReceive('getProtocol')->andReturn(Protocol::JSONRPC_HTTP);

        $msg = new Msg($api, $barrier);
        $msg->init('gid-jrpc');
        $payload = ['payload' => 'value'];
        $msg->add('testAction1', $payload)->add('testAction2', $payload);

        $this->assertSame([json_encode($payload), json_encode($payload)], TransContext::getPayloads());
        $this->assertSame([['action' => 'testAction1'], ['action' => 'testAction2']], TransContext::getSteps());
    }

    public function testAddUseGrpcProtocol()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);

        $api->shouldReceive('getProtocol')->andReturn(Protocol::GRPC);

        $msg = new Msg($api, $barrier);
        $msg->init('gid-grpc');

        $payload1 = new DtmRequest();
        $payload1->setCustomedData('payload1');
        $msg->add('testAction1', $payload1);

        $payload2 = new DtmRequest();
        $payload2->setCustomedData('payload2');
        $msg->add('testAction2', $payload2);

        $this->assertSame([$payload1->serializeToString(), $payload2->serializeToString()], TransContext::getBinPayloads());
        $this->assertSame([['action' => 'testAction1'], ['action' => 'testAction2']], TransContext::getSteps());
    }

    public function testPrepareAndDelaySubmit()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);

        $api->shouldReceive('prepare')->once()->andReturn('success');
        $api->shouldReceive('submit')->once()->andReturnUsing(function (array $body) {
            $this->assertSame(json_encode(['delay' => 30]), $body['custom_data'] ?? null);
            return 'success';
        });

        $msg = new Msg($api, $barrier);
        $msg->init('gid-delay');
        $msg->setDelay(30);
        $this->assertSame('success', $msg->prepare('testQueryPrepared'));
        $this->assertSame('testQueryPrepared', TransContext::getQueryPrepared());
        $this->assertSame('success', $msg->submit());
    }

    public function testDoAndSubmitSuccess()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);

        $barrier->shouldReceive('barrierFrom')->once();
        $api->shouldReceive('prepare')->once()->andReturn('success');
        $api->shouldReceive('submit')->once()->andReturn('success');

        $msg = new Msg($api, $barrier);
        $msg->init('gid-ok');
        $called = false;
        $msg->doAndSubmit('testQuery', function () use (&$called) {
            $called = true;
        });
        $this->assertTrue($called);
    }

    public function testDoAndSubmitThrowFailureDirectlyAborts()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);

        $barrier->shouldReceive('barrierFrom')->once();
        $api->shouldReceive('prepare')->once()->andReturn('success');
        $api->shouldNotReceive('submit');
        $api->shouldNotReceive('transRequestBranch');
        $api->shouldReceive('abort')->once()->with([
            'gid' => 'gid-fail',
            'trans_type' => TransType::MSG,
        ]);

        $msg = new Msg($api, $barrier);
        $msg->init('gid-fail');

        $this->expectException(FailureException::class);
        $msg->doAndSubmit('testQuery', function () {
            throw new FailureException();
        });
    }

    public function testDoAndSubmitThrowUnknownExceptionAndQueryPreparedSucceedsTriggersSubmit()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);

        $barrier->shouldReceive('barrierFrom')->once();
        $api->shouldReceive('prepare')->once()->andReturn('success');
        $api->shouldReceive('transRequestBranch')->once()->andReturn('ok');
        $api->shouldReceive('submit')->once()->andReturn('success');
        $api->shouldNotReceive('abort');

        $msg = new Msg($api, $barrier);
        $msg->init('gid-query-ok');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('post-commit-error');
        $msg->doAndSubmit('testQuery', function () {
            throw new RuntimeException('post-commit-error');
        });
    }

    public function testDoAndSubmitThrowUnknownExceptionAndQueryPreparedFailsTriggersAbort()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);

        $barrier->shouldReceive('barrierFrom')->once();
        $api->shouldReceive('prepare')->once()->andReturn('success');
        $api->shouldReceive('transRequestBranch')->once()->andThrow(new FailureException());
        $api->shouldReceive('abort')->once()->with([
            'gid' => 'gid-query-fail',
            'trans_type' => TransType::MSG,
        ]);
        $api->shouldNotReceive('submit');

        $msg = new Msg($api, $barrier);
        $msg->init('gid-query-fail');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('local-error');
        $msg->doAndSubmit('testQuery', function () {
            throw new RuntimeException('local-error');
        });
    }

    public function testDoAndSubmitThrowUnknownExceptionAndQueryPreparedTimeoutNeitherSubmitsNorAborts()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);

        $barrier->shouldReceive('barrierFrom')->once();
        $api->shouldReceive('prepare')->once()->andReturn('success');
        $api->shouldReceive('transRequestBranch')->once()->andThrow(new RequestException('timeout', 504));
        $api->shouldNotReceive('abort');
        $api->shouldNotReceive('submit');

        $msg = new Msg($api, $barrier);
        $msg->init('gid-query-timeout');

        $this->expectException(RuntimeException::class);
        $msg->doAndSubmit('testQuery', function () {
            throw new RuntimeException('local-unknown-error');
        });
    }
}
