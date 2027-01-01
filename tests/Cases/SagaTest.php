<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClientTest\Cases;

use DtmClient\Api\ApiInterface;
use DtmClient\Constants\Protocol;
use DtmClient\Constants\TransType;
use DtmClient\Grpc\Message\DtmBranchRequest;
use DtmClient\Saga;
use DtmClient\TransContext;

class SagaTest extends AbstractTestCase
{
    public function testInit()
    {
        $api = \Mockery::mock(ApiInterface::class);

        $api->shouldReceive('generateGid')->andReturn('GidStub');

        $saga = new Saga($api);
        $saga->init();
        $this->assertSame('GidStub', TransContext::getGid());
        $this->assertSame(TransType::SAGA, TransContext::getTransType());
        $this->assertSame('', TransContext::getBranchId());

        $saga->init('test');
        $this->assertSame('test', TransContext::getGid());
    }

    public function testInitResetsPreviousTransactionState()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $api->shouldReceive('getProtocol')->andReturn(Protocol::HTTP);

        $saga = new Saga($api);
        $saga->init('gid-1');
        $saga->add('action1', 'comp1', ['k' => 1])
            ->add('action2', 'comp2', ['k' => 2]);
        $this->assertCount(2, TransContext::getSteps());

        // 同协程连续初始化第二个 Saga，前序步骤、载荷与 dtm 必须被清空
        TransContext::setDtm('127.0.0.1:36790');
        $saga->init('gid-2');
        $saga->add('action3', 'comp3', ['k' => 3]);
        $this->assertSame('gid-2', TransContext::getGid());
        $this->assertNull(TransContext::getDtm());
        $this->assertSame([['action' => 'action3', 'compensate' => 'comp3']], TransContext::getSteps());
        $this->assertSame([json_encode(['k' => 3])], TransContext::getPayloads());
    }

    public function testAddUseHttp()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $api->shouldReceive('getProtocol')->andReturn(Protocol::HTTP);

        $saga = new Saga($api);
        $saga->init('gid-http');
        $result = $saga->add('testAction', 'compensate', ['test' => 'message']);
        $this->assertEquals($saga, $result);
        $this->assertEquals([['action' => 'testAction', 'compensate' => 'compensate']], TransContext::getSteps());
        $this->assertEquals([json_encode(['test' => 'message'])], TransContext::getPayloads());
    }

    public function testAddUseJsonRpcHttp()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $api->shouldReceive('getProtocol')->andReturn(Protocol::JSONRPC_HTTP);

        $saga = new Saga($api);
        $saga->init('gid-jrpc');
        $result = $saga->add('testAction', 'compensate', ['test' => 'message']);
        $this->assertEquals($saga, $result);
        $this->assertEquals([['action' => 'testAction', 'compensate' => 'compensate']], TransContext::getSteps());
        $this->assertEquals([json_encode(['test' => 'message'])], TransContext::getPayloads());
    }

    public function testAddUseGrpc()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $api->shouldReceive('getProtocol')->andReturn(Protocol::GRPC);

        $saga = new Saga($api);
        $saga->init('gid-grpc');

        $payload = new DtmBranchRequest();
        $payload->setData(['test' => 'message']);
        $result = $saga->add('testAction', 'compensate', $payload);
        $this->assertEquals($saga, $result);
        $this->assertEquals([['action' => 'testAction', 'compensate' => 'compensate']], TransContext::getSteps());
        $this->assertEquals([$payload->serializeToString()], TransContext::getBinPayloads());
    }

    public function testAddBranchOrderAndEnableConcurrent()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $api->shouldReceive('submit')->andReturnTrue();

        $saga = new Saga($api);
        $saga->init('gid-concurrent');
        $saga->enableConcurrent()
            ->addBranchOrder(1, [0])
            ->addBranchOrder(2, [1]);

        $this->assertTrue($saga->submit());
        $this->assertSame(json_encode([
            'concurrent' => true,
            'orders' => [
                1 => [0],
                2 => [1],
            ],
        ]), TransContext::getCustomData());
    }

    public function testEnableConcurrentWithoutAddBranchOrders()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $api->shouldReceive('submit')->andReturnTrue();

        $saga = new Saga($api);
        $saga->init('gid-concurrent-no-orders');
        $saga->enableConcurrent();
        $saga->submit();

        $this->assertSame(json_encode([
            'concurrent' => true,
            'orders' => null,
        ]), TransContext::getCustomData());
    }

    public function testSubmitWithoutConcurrent()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $api->shouldReceive('submit')->andReturnTrue();

        $saga = new Saga($api);
        $saga->init('gid-normal');

        $result = $saga->submit();
        $this->assertTrue($result);
        $this->assertSame(null, TransContext::getCustomData());
    }
}
