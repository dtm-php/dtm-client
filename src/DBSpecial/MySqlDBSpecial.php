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
        // 允许常见自定义 gid 字符（如 :、@、/ 等），严格拦截引号、反斜杠、分号与空白控制字符以防 SQL 注入
        if ($xaId === '' || preg_match('/[\'\\\\;\s\x00-\x1f\x7f]/', $xaId) === 1) {
            throw new InvalidArgumentException(sprintf('Invalid XA ID: %s', $xaId));
        }
        return sprintf("XA %s '%s'", $normalized, $xaId);
    }
}
