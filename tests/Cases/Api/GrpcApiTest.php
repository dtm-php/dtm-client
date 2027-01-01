<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClientTest\Cases\Api;

use DtmClient\Api\GrpcApi;
use DtmClient\Api\RequestBranch;
use DtmClient\Exception\FailureException;
use DtmClient\Exception\OngoingException;
use DtmClient\Grpc\GrpcClientManager;
use DtmClient\Grpc\Message\DtmRequest;
use DtmClient\Grpc\Message\DtmTransOptions;
use DtmClient\Grpc\UniversalGrpcClient;
use DtmClientTest\Cases\AbstractTestCase;
use Google\Protobuf\GPBEmpty;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Coroutine\Channel\Pool as ChannelPool;
use Hyperf\Grpc\StatusCode;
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
            'request_timeout' => 8,
            'retry_limit' => 3,
        ]);

        $this->assertInstanceOf(DtmTransOptions::class, $options);
        $this->assertTrue($options->getWaitResult());
        $this->assertSame(15, (int) $options->getRetryInterval());
        $this->assertSame(8, (int) $options->getRequestTimeout());
        $this->assertSame(3, (int) $options->getRetryLimit());

        $reqRef = new \ReflectionMethod($grpcApi, 'transferToRequest');
        $reqRef->setAccessible(true);
        /** @var DtmRequest $req */
        $req = $reqRef->invoke($grpcApi, ['gid' => 'g1', 'rollback_reason' => '库存不足']);
        $this->assertSame('库存不足', $req->getRollbackReason());

        $this->assertNull($ref->invoke($grpcApi, ['gid' => 'only-gid']));
    }

    public function testTransRequestBranchRecognizesOfficialGrpcStatusCodes()
    {
        $config = Mockery::mock(ConfigInterface::class);
        $client = Mockery::mock(UniversalGrpcClient::class);
        $client->shouldReceive('invoke')->once()->andReturn(['FAILURE', StatusCode::ABORTED, null]);
        $client->shouldReceive('invoke')->once()->andReturn(['ONGOING', StatusCode::FAILED_PRECONDITION, null]);

        $manager = Mockery::mock(GrpcClientManager::class);
        $manager->shouldReceive('getClient')->with('127.0.0.1:9503')->andReturn($client);

        $grpcApi = new GrpcApi($config, $manager);
        $rb = new RequestBranch();
        $rb->url = '127.0.0.1:9503/pkg.Svc/Method';
        $rb->grpcArgument = new GPBEmpty();

        try {
            $grpcApi->transRequestBranch($rb);
            $this->fail('Expected FailureException for StatusCode::ABORTED');
        } catch (FailureException) {
            $this->assertTrue(true);
        }

        $this->expectException(OngoingException::class);
        $grpcApi->transRequestBranch($rb);
    }

    public function testGrpcClientThrowsOnNonOkGlobalCallStatus()
    {
        $client = new class('127.0.0.1:36790') extends \DtmClient\Grpc\GrpcClient {
            protected function _simpleRequest(
                string $method,
                \Google\Protobuf\Internal\Message $argument,
                $deserialize,
                array $metadata = [],
                array $options = []
            ) {
                return ['storage: NotFound', StatusCode::NOT_FOUND, null];
            }
        };

        $this->expectException(\DtmClient\Exception\RequestException::class);
        $this->expectExceptionMessage('storage: NotFound');
        $client->transCallDtm(new DtmRequest(), 'abort');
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
