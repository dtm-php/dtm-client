<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClient\DBSpecial;

use DtmClient\Exception\InvalidArgumentException;

class MySqlDBSpecial implements DBSpecialInterface
{
    private const ALLOWED_XA_COMMANDS = ['start', 'end', 'prepare', 'commit', 'rollback', 'abort'];

    public function getPlaceHoldSQL(string $sql): string
    {
        return $sql;
    }

    public function getXaSQL(string $command, string $xaId): string
    {
        $normalized = strtolower($command);
        if (! in_array($normalized, self::ALLOWED_XA_COMMANDS, true)) {
            throw new InvalidArgumentException(sprintf('Invalid XA command: %s', $command));
        }
        if ($normalized === 'abort') {
            $normalized = 'rollback';
        }
        if (! preg_match('/^[a-zA-Z0-9_\-\.]+$/', $xaId)) {
            throw new InvalidArgumentException(sprintf('Invalid XA ID: %s', $xaId));
        }
        return sprintf("XA %s '%s'", $normalized, $xaId);
    }
}
