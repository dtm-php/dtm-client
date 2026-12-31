<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClientTest\Cases\Api;

use DtmClient\Api\GrpcApi;
use DtmClient\Grpc\GrpcClientManager;
use DtmClient\Grpc\Message\DtmTransOptions;
use DtmClientTest\Cases\AbstractTestCase;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Coroutine\Channel\Pool as ChannelPool;
use Hyperf\GrpcClient\BaseClient;
use Mockery;
use Psr\Container\ContainerInterface;

/**
 * @internal
 * @coversNothing
 */
class GrpcApiTest extends AbstractTestCase
{
    public function testGrpcApiConstructor()
    {
        $this->assertTrue($this->createGrpcApi() instanceof GrpcApi);
    }

    public function testGenerateGid()
    {
        $grpcApi = $this->createGrpcApi();
        $result = $grpcApi->generateGid();
        $this->assertEquals('22', $result);
    }

    public function testTransferToTransOptionsWithPartialOptions()
    {
        $grpcApi = $this->createGrpcApi();
        $ref = new \ReflectionMethod($grpcApi, 'transferToTransOptions');
        $ref->setAccessible(true);

        /** @var ?DtmTransOptions $options */
        $options = $ref->invoke($grpcApi, [
            'wait_result' => true,
            'retry_interval' => 15,
        ]);

        $this->assertInstanceOf(DtmTransOptions::class, $options);
        $this->assertTrue($options->getWaitResult());
        $this->assertSame(15, (int) $options->getRetryInterval());

        $this->assertNull($ref->invoke($grpcApi, ['gid' => 'only-gid']));
    }

    protected function createGrpcApi(): GrpcApi
    {
        $container = $this->createContainer();
        return $container->get(GrpcApi::class);
    }

    protected function createContainer(): ContainerInterface|Mockery\MockInterface|Mockery\LegacyMockInterface
    {
        $config = Mockery::mock(ConfigInterface::class);
        $config->shouldReceive('get')->with('dtm.server', '127.0.0.1')->andReturn('127.0.0.1');
        $config->shouldReceive('get')->with('dtm.port.http', 36789)->andReturn(36789);
        $config->shouldReceive('get')->with('dtm.port.grpc', 36790)->andReturn(36790);
        $container = Mockery::mock(ContainerInterface::class);
        $grpcClientManagerStub = Mockery::mock(GrpcClientManager::class);
        $grpcClientManagerStub->shouldReceive('getClient')->andReturn(Mockery::mock(BaseClient::class));
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn($config);
        $container->shouldReceive('get')->with(ChannelPool::class)->andReturn(new ChannelPool());
        $container->shouldReceive('get')->with(GrpcApi::class)->andReturn(
            new GrpcApiStub($container->get(ConfigInterface::class), $grpcClientManagerStub)
        );
        ApplicationContext::setContainer($container);
        return $container;
    }
}
