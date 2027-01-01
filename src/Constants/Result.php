<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClient\Constants;

use Psr\Http\Message\ResponseInterface;

class Result
{
    // FAILURE for result of a trans/trans branch
    public const FAILURE = 'FAILURE';

    public const FAILURE_STATUS = 409;

    // SUCCESS for result of a trans/trans branch
    public const SUCCESS = 'SUCCESS';

    public const SUCCESS_STATUS = 200;

    // ONGOING for result of a trans/trans branch
    public const ONGOING = 'ONGOING';

    public const ONGOING_STATUS = 425;

    // error of DUPLICATED for only msg if QueryPrepared executed before call. then DoAndSubmit return this error
    public const ERR_DUPLICATED = 'DUPLICATED';

    public const ERR_DUPLICATED_STATUS = 425;

    public const OK_STATUS = 0;

    public const OK = 'OK';

    // JSON-RPC 官方错误码（对齐 dtmimp/consts.go）
    public const JRPC_CODE_FAILURE = -32901;

    public const JRPC_CODE_ONGOING = -32902;

    public static function isOngoing(ResponseInterface|array $response): bool
    {
        if (is_array($response)) {
            if (isset($response['error']['code'])) {
                return in_array($response['error']['code'], [self::ONGOING_STATUS, self::JRPC_CODE_ONGOING], true);
            }
            return false;
        }
        if ($response->getStatusCode() === self::ONGOING_STATUS) {
            return true;
        }
        $body = self::getBodyContents($response);
        return $body !== null && self::bodyMatchesMarker($body, self::ONGOING);
    }

    public static function isSuccess(ResponseInterface|array $response): bool
    {
        if (is_array($response)) {
            return array_key_exists('result', $response) && ! isset($response['error']);
        }
        if ($response->getStatusCode() !== self::SUCCESS_STATUS) {
            return false;
        }
        $body = self::getBodyContents($response);
        if ($body === null) {
            return true;
        }
        return ! self::bodyMatchesMarker($body, self::FAILURE) && ! self::bodyMatchesMarker($body, self::ONGOING);
    }

    public static function isFailure(ResponseInterface|array $response): bool
    {
        if (is_array($response)) {
            if (isset($response['error']['code'])) {
                return in_array($response['error']['code'], [self::FAILURE_STATUS, self::JRPC_CODE_FAILURE], true);
            }
            return false;
        }
        if ($response->getStatusCode() === self::FAILURE_STATUS) {
            return true;
        }
        $body = self::getBodyContents($response);
        return $body !== null && self::bodyMatchesMarker($body, self::FAILURE);
    }

    public static function isErrDuplicated(ResponseInterface|array $response): bool
    {
        if (is_array($response)) {
            $message = (string) ($response['error']['message'] ?? '');
            return $message !== '' && str_contains($message, self::ERR_DUPLICATED);
        }
        $body = self::getBodyContents($response);
        return $body !== null && self::bodyMatchesMarker($body, self::ERR_DUPLICATED);
    }

    /**
     * 安全读取可重复读取的响应流：
     * - Hyperf SwooleStream 的 isSeekable() 恒为 false，但 getContents() 直接返回内存字符串且不消费流；
     * - 其余可 seek 流通过 rewind + getContents + rewind 读取；
     * - 真正不可 seek 的流式响应返回 null，避免提前消费。
     */
    protected static function getBodyContents(ResponseInterface $response): ?string
    {
        $stream = $response->getBody();
        if (class_exists(\Hyperf\HttpMessage\Stream\SwooleStream::class) && $stream instanceof \Hyperf\HttpMessage\Stream\SwooleStream) {
            return $stream->getContents();
        }
        if (! $stream->isSeekable()) {
            return null;
        }
        $stream->rewind();
        $contents = $stream->getContents();
        $stream->rewind();
        return $contents;
    }

    /**
     * 兼容旧版 DTM（HTTP 200 + {"dtm_result":"FAILURE"} 或纯文本关键字），
     * 同时避免普通业务 JSON 数据中的字段值恰好包含 FAILURE/ONGOING 被误判。
     */
    protected static function bodyMatchesMarker(string $body, string $marker): bool
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return false;
        }
        if ($trimmed === $marker) {
            return true;
        }
        if (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return ($decoded['dtm_result'] ?? null) === $marker;
            }
        }
        return str_contains($trimmed, $marker);
    }
}
