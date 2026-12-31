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
        return $response->getStatusCode() === self::ONGOING_STATUS
            || str_contains(self::getBodyContents($response), self::ONGOING);
    }

    public static function isSuccess(ResponseInterface|array $response): bool
    {
        if (is_array($response)) {
            return isset($response['result']) && ! isset($response['error']);
        }
        if ($response->getStatusCode() !== self::SUCCESS_STATUS) {
            return false;
        }
        $body = self::getBodyContents($response);
        return ! str_contains($body, self::FAILURE) && ! str_contains($body, self::ONGOING);
    }

    public static function isFailure(ResponseInterface|array $response): bool
    {
        if (is_array($response)) {
            if (isset($response['error']['code'])) {
                return in_array($response['error']['code'], [self::FAILURE_STATUS, self::JRPC_CODE_FAILURE], true);
            }
            return false;
        }
        return $response->getStatusCode() === self::FAILURE_STATUS
            || str_contains(self::getBodyContents($response), self::FAILURE);
    }

    public static function isErrDuplicated(ResponseInterface|array $response): bool
    {
        if (is_array($response)) {
            if (isset($response['error']['code'])) {
                return $response['error']['code'] === self::ERR_DUPLICATED_STATUS;
            }
            return false;
        }
        return $response->getStatusCode() === self::ERR_DUPLICATED_STATUS
            || str_contains(self::getBodyContents($response), self::ERR_DUPLICATED);
    }

    protected static function getBodyContents(ResponseInterface $response): string
    {
        $stream = $response->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $contents = $stream->getContents();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        return $contents;
    }
}
