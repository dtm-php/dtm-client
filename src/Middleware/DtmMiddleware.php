<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClient\Middleware;

use DtmClient\Annotation\Barrier as BarrierAnnotation;
use DtmClient\Barrier;
use DtmClient\Constants\Protocol;
use DtmClient\Constants\Result;
use DtmClient\Exception\FailureException;
use DtmClient\Exception\OngoingException;
use DtmClient\Exception\RuntimeException;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Di\Annotation\AnnotationCollector;
use Hyperf\Grpc\StatusCode;
use Hyperf\HttpMessage\Stream\SwooleStream;
use Hyperf\HttpServer\Router\Dispatched;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class DtmMiddleware implements MiddlewareInterface
{
    protected Barrier $barrier;

    protected ResponseInterface $response;

    protected ConfigInterface $config;

    protected StdoutLoggerInterface $logger;

    public function __construct(Barrier $barrier, ResponseInterface $response, ConfigInterface $config, StdoutLoggerInterface $logger)
    {
        $this->barrier = $barrier;
        $this->response = $response;
        $this->config = $config;
        $this->logger = $logger;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $params = $request->getQueryParams();
        // 仅在 JSON-RPC 协议且 Query 为空时才从请求体提取事务参数，避免普通 HTTP 业务 POST 请求误触发 Barrier
        if (empty($params) && $this->config->get('dtm.protocol') === Protocol::JSONRPC_HTTP) {
            $parsedBody = $request->getParsedBody();
            if (is_array($parsedBody)) {
                $params = $parsedBody;
            }
        }
        $headers = $request->getHeaders();
        $transType = $headers['dtm-trans_type'][0] ?? $params['trans_type'] ?? null;
        $gid = $headers['dtm-gid'][0] ?? $params['gid'] ?? null;
        $branchId = $headers['dtm-branch_id'][0] ?? $params['branch_id'] ?? null;
        $op = $headers['dtm-op'][0] ?? $params['op'] ?? null;
        $phase2Url = $headers['dtm-phase2_url'][0] ?? $params['phase2_url'] ?? null;
        $dtm = $headers['dtm-dtm'][0] ?? null;

        if ($transType && $gid && $branchId && $op) {
            $this->barrier->barrierFrom((string) $transType, (string) $gid, (string) $branchId, (string) $op, $phase2Url ? (string) $phase2Url : null, $dtm ? (string) $dtm : null);
        }

        /** @var Dispatched $dispatched */
        $dispatched = $request->getAttribute(Dispatched::class);
        if ($dispatched instanceof Dispatched && ! empty($dispatched->handler->callback)) {
            $callback = $dispatched->handler->callback;

            if (is_callable($callback)) {
                // unsupported use barrier in callable
                return $handler->handle($request);
            }

            $router = $this->parserRouter($callback);
            $class = $router['class'];
            $method = $router['method'];

            $barrier = $this->config->get('dtm.barrier.apply', []);

            $businessCall = function () use ($handler, $request) {
                return $handler->handle($request);
            };

            if (in_array($class . '::' . $method, $barrier)) {
                return $this->handlerBarrierCall($businessCall, $request);
            }

            $annotations = AnnotationCollector::getClassMethodAnnotation($class, $method);

            if (isset($annotations[BarrierAnnotation::class])) {
                /** @var BarrierAnnotation $barrierAnnotation */
                $barrierAnnotation = $annotations[BarrierAnnotation::class];
                return $this->handlerBarrierCall($businessCall, $request, $barrierAnnotation->dbType);
            }
        }

        return $handler->handle($request);
    }

    protected function parserRouter(array|string $callback): array
    {
        if (is_array($callback)) {
            [$class, $method] = $callback;
        }

        if (is_string($callback) && str_contains($callback, '@')) {
            [$class, $method] = explode('@', $callback);
        }

        if (is_string($callback) && str_contains($callback, '::')) {
            [$class, $method] = explode('::', $callback);
        }

        if (! isset($class) || ! isset($method)) {
            throw new RuntimeException('router not exist');
        }

        return ['class' => $class, 'method' => $method];
    }

    protected function handlerBarrierCall(callable $businessCall, ?ServerRequestInterface $request = null, ?string $dbType = null): ResponseInterface
    {
        $isGrpc = $this->isGRPC($request);
        $response = $this->response;
        if ($isGrpc) {
            $response = $response
                ->withBody(new SwooleStream(\DtmClient\Grpc\GrpcParser::serializeMessage(null)))
                ->withAddedHeader('Server', 'Hyperf')
                ->withAddedHeader('Content-Type', 'application/grpc')
                ->withAddedHeader('trailer', 'grpc-status, grpc-message');
        }

        $businessResponse = null;
        $wrappedCall = function () use ($businessCall, &$businessResponse) {
            $businessResponse = $businessCall();
            return $businessResponse;
        };

        try {
            $skipped = $this->barrier->call($wrappedCall, $dbType);
            if (! $skipped && $businessResponse instanceof ResponseInterface) {
                return $businessResponse;
            }
            $response = $response->withStatus(Result::SUCCESS_STATUS);
            if ($isGrpc) {
                return $this->withGrpcTrailer($response, StatusCode::OK, 'ok');
            }
            return $response
                ->withAddedHeader('Content-Type', 'application/json')
                ->withBody(new SwooleStream(json_encode(['dtm_result' => Result::SUCCESS])));
        } catch (OngoingException $ongoingException) {
            // 对齐官方 dtmgrpc：Ongoing 对应 gRPC FailedPrecondition (9)（同时捕获继承自此类的旧 OngingException）
            return $this->buildErrorResponse($response, $isGrpc, $ongoingException->getCode(), $ongoingException->getMessage(), StatusCode::FAILED_PRECONDITION);
        } catch (FailureException $failureException) {
            // 对齐官方 dtmgrpc：Failure 对应 gRPC Aborted (10)
            return $this->buildErrorResponse($response, $isGrpc, $failureException->getCode(), $failureException->getMessage(), StatusCode::ABORTED);
        } catch (\Throwable $throwable) {
            $this->logger->error((string) $throwable);
            // 对齐官方 dtmcli::Result2HttpJSON：未知异常返回 HTTP 500，交由 DTM 按退避策略重试
            return $this->buildErrorResponse($response, $isGrpc, 500, $throwable->getMessage(), StatusCode::INTERNAL);
        }
    }

    protected function buildErrorResponse(ResponseInterface $response, bool $isGrpc, int $httpStatus, string $message, int $grpcStatus): ResponseInterface
    {
        if ($isGrpc) {
            return $this->withGrpcTrailer($response->withStatus(200), $grpcStatus, $message);
        }

        return $response
            ->withStatus($httpStatus)
            ->withAddedHeader('Content-Type', 'application/json')
            ->withBody(new SwooleStream(json_encode(['error' => $message], JSON_UNESCAPED_UNICODE)));
    }

    protected function withGrpcTrailer(ResponseInterface $response, int $grpcStatus, string $message): ResponseInterface
    {
        if (method_exists($response, 'withTrailer')) {
            return $response
                ->withTrailer('grpc-status', (string) $grpcStatus)
                ->withTrailer('grpc-message', $message);
        }
        return $response;
    }

    protected function isGRPC(?ServerRequestInterface $request = null): bool
    {
        if ($request !== null) {
            $contentType = strtolower($request->getHeaderLine('content-type'));
            if ($contentType !== '') {
                return str_starts_with($contentType, 'application/grpc');
            }
        }
        return $this->config->get('dtm.protocol') === Protocol::GRPC;
    }

}
