<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClient\Grpc;

use DtmClient\Constants\Result;
use DtmClient\Exception\FailureException;
use DtmClient\Exception\GenerateException;
use DtmClient\Exception\OngingException;
use DtmClient\Exception\RequestException;
use DtmClient\Grpc\Message\DtmGidReply;
use Google\Protobuf\GPBEmpty;
use Google\Protobuf\Internal\Message;
use Hyperf\Grpc\StatusCode;

class GrpcClient extends UniversalGrpcClient
{
    protected const SERVICE = '/dtmgimp.Dtm/';

    public function newGid(): DtmGidReply
    {
        [$reply, $status] = $this->_simpleRequest(
            self::SERVICE . 'NewGid',
            new GPBEmpty(),
            [DtmGidReply::class, 'decode']
        );
        $this->assertGrpcStatus($reply, (int) $status);
        if (! $reply instanceof DtmGidReply) {
            throw new GenerateException('Invalid gRPC NewGid response');
        }
        return $reply;
    }

    public function transCallDtm(Message $argument, string $operation, string $replyClass = '')
    {
        [$reply, $status] = $this->_simpleRequest(
            self::SERVICE . ucfirst($operation),
            $argument,
            [$replyClass ?: GPBEmpty::class, 'decode']
        );
        $this->assertGrpcStatus($reply, (int) $status);
        return $reply;
    }

    protected function assertGrpcStatus(mixed $reply, int $status): void
    {
        if ($status === StatusCode::FAILED_PRECONDITION || $status === Result::ONGOING_STATUS) {
            throw new OngingException();
        }
        if ($status === StatusCode::ABORTED) {
            if (is_string($reply) && str_contains($reply, Result::ONGOING)) {
                throw new OngingException();
            }
            throw new FailureException();
        }
        if ($status === Result::FAILURE_STATUS) {
            throw new FailureException();
        }
        if ($status !== Result::OK_STATUS) {
            $message = $reply instanceof Message ? $reply->serializeToString() : (string) $reply;
            throw new RequestException($message, $status);
        }
    }
}
