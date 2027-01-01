<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClientTest\Cases;

use DtmClient\Barrier;
use DtmClient\Constants\Protocol;
use DtmClient\Constants\Result;
use DtmClient\Exception\FailureException;
use DtmClient\Exception\OngoingException;
use DtmClient\Exception\OngingException;
use DtmClient\Middleware\DtmMiddleware;
use FastRoute\Dispatcher;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Grpc\StatusCode;
use Hyperf\HttpMessage\Server\Request as Psr7Request;
use Hyperf\HttpMessage\Server\Response as Psr7Response;
use Hyperf\HttpMessage\Stream\SwooleStream;
use Hyperf\HttpMessage\Uri\Uri;
use Hyperf\HttpServer\Router\Dispatched;
use Hyperf\HttpServer\Router\Handler;
use Mockery;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

class DtmMiddlewareTest extends AbstractTestCase
{
    public function testPreservesBusinessResponseBodyWhenNotSkipped()
    {
        $barrier = Mockery::mock(Barrier::class);
        $barrier->shouldReceive('barrierFrom')->once();
        $barrier->shouldReceive('call')->once()->andReturnUsing(function (callable $cb) {
            $cb();
            return false;
        });

        $response = $this->runMiddleware($barrier, function () {
            return (new Psr7Response())
                ->withStatus(200)
                ->withAddedHeader('X-Biz', 'ok')
                ->withBody(new SwooleStream('{"order_no":"ORD-100"}'));
        });

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', $response->getHeaderLine('X-Biz'));
        $this->assertSame('{"order_no":"ORD-100"}', (string) $response->getBody());
    }

    public function testReturns200JsonWhenBarrierSkipsExecution()
    {
        $barrier = Mockery::mock(Barrier::class);
        $barrier->shouldReceive('barrierFrom')->once();
        $barrier->shouldReceive('call')->once()->andReturn(true);

        $response = $this->runMiddleware($barrier, function () {
            $this->fail('空补偿或幂等拦截时不应执行业务闭包');
        });

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(json_encode(['dtm_result' => Result::SUCCESS]), (string) $response->getBody());
    }

    public function testReturns500OnUnknownThrowableAlignedWithOfficialResult2HttpJSON()
    {
        $barrier = Mockery::mock(Barrier::class);
        $barrier->shouldReceive('barrierFrom')->once();
        $barrier->shouldReceive('call')->once()->andThrow(new RuntimeException('数据库连接闪断'));

        $logger = Mockery::mock(StdoutLoggerInterface::class);
        $logger->shouldReceive('error')->once();

        $response = $this->runMiddleware($barrier, fn () => new Psr7Response(), $logger);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('数据库连接闪断', (string) $response->getBody());
    }

    public function testReturns409OnFailureExceptionAnd425OnOngoingException()
    {
        $barrierFail = Mockery::mock(Barrier::class);
        $barrierFail->shouldReceive('barrierFrom')->once();
        $barrierFail->shouldReceive('call')->once()->andThrow(new FailureException());
        $respFail = $this->runMiddleware($barrierFail, fn () => new Psr7Response());
        $this->assertSame(409, $respFail->getStatusCode());

        $barrierOngoing = Mockery::mock(Barrier::class);
        $barrierOngoing->shouldReceive('barrierFrom')->once();
        $barrierOngoing->shouldReceive('call')->once()->andThrow(new OngingException());
        $respOngoing = $this->runMiddleware($barrierOngoing, fn () => new Psr7Response());
        $this->assertSame(425, $respOngoing->getStatusCode());
    }

    public function testHttpProtocolDoesNotExtractTransParamsFromParsedBody()
    {
        $barrier = Mockery::mock(Barrier::class);
        $barrier->shouldNotReceive('barrierFrom');

        $config = Mockery::mock(ConfigInterface::class);
        $config->shouldReceive('get')->with('dtm.protocol')->andReturn(Protocol::HTTP);
        $logger = Mockery::mock(StdoutLoggerInterface::class);

        $middleware = new DtmMiddleware($barrier, new Psr7Response(), $config, $logger);
        $request = (new Psr7Request('POST', new Uri('http://127.0.0.1/biz')))
            ->withParsedBody([
                'trans_type' => 'tcc',
                'gid' => 'biz-gid-1',
                'branch_id' => '01',
                'op' => 'try',
            ]);

        $handler = new class() implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Psr7Response())->withStatus(200)->withBody(new SwooleStream('biz-ok'));
            }
        };

        $resp = $middleware->process($request, $handler);
        $this->assertSame('biz-ok', (string) $resp->getBody());
    }

    public function testGrpcUsesStandardAbortedAndFailedPreconditionStatusCodes()
    {
        $barrierFail = Mockery::mock(Barrier::class);
        $barrierFail->shouldReceive('barrierFrom')->once();
        $barrierFail->shouldReceive('call')->once()->andThrow(new FailureException());
        $respFail = $this->runMiddleware($barrierFail, fn () => new Psr7Response(), null, 'application/grpc');
        $this->assertSame(200, $respFail->getStatusCode());
        $this->assertSame((string) StatusCode::ABORTED, $respFail->getTrailer('grpc-status'));

        $barrierOngoing = Mockery::mock(Barrier::class);
        $barrierOngoing->shouldReceive('barrierFrom')->once();
        $barrierOngoing->shouldReceive('call')->once()->andThrow(new OngoingException());
        $respOngoing = $this->runMiddleware($barrierOngoing, fn () => new Psr7Response(), null, 'application/grpc');
        $this->assertSame(200, $respOngoing->getStatusCode());
        $this->assertSame((string) StatusCode::FAILED_PRECONDITION, $respOngoing->getTrailer('grpc-status'));

        // HTTP 下直接抛出拼写正确的 OngoingException 也应返回 425 而非 500
        $barrierOngoingHttp = Mockery::mock(Barrier::class);
        $barrierOngoingHttp->shouldReceive('barrierFrom')->once();
        $barrierOngoingHttp->shouldReceive('call')->once()->andThrow(new OngoingException());
        $respOngoingHttp = $this->runMiddleware($barrierOngoingHttp, fn () => new Psr7Response());
        $this->assertSame(425, $respOngoingHttp->getStatusCode());
    }

    protected function runMiddleware(Barrier $barrier, callable $handlerCallback, ?StdoutLoggerInterface $logger = null, string $contentType = 'application/json'): ResponseInterface
    {
        $config = Mockery::mock(ConfigInterface::class);
        $config->shouldReceive('get')->with('dtm.barrier.apply', [])->andReturn(['DummyCtrl::action']);
        $config->shouldReceive('get')->with('dtm.protocol')->andReturn(Protocol::HTTP);

        $logger ??= Mockery::mock(StdoutLoggerInterface::class);
        $middleware = new DtmMiddleware($barrier, new Psr7Response(), $config, $logger);

        $request = (new Psr7Request('POST', new Uri('http://127.0.0.1/test')))
            ->withAddedHeader('content-type', $contentType)
            ->withQueryParams([
                'trans_type' => 'tcc',
                'gid' => 'gid-mw-1',
                'branch_id' => '01',
                'op' => 'try',
            ])
            ->withAttribute(Dispatched::class, new Dispatched([
                Dispatcher::FOUND,
                new Handler(['DummyCtrl', 'action'], '/test'),
                [],
            ]));

        $handler = new class($handlerCallback) implements RequestHandlerInterface {
            public function __construct(private $cb)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->cb)($request);
            }
        };

        return $middleware->process($request, $handler);
    }
}
