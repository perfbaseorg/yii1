<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Support;

/**
 * The arguments of a command given as one line, as a shell would split them.
 */
class CommandLine
{
    /**
     * @return array<int, string>
     */
    public static function split(string $line): array
    {
        preg_match_all('/(?>[^\s"\']+|"(?>[^"\\\\]|\\\\.)*"|\'[^\']*\'|["\'])+/s', $line, $words);

        return array_map(static function (string $word): string {
            return (string) preg_replace_callback(
                '/"((?>[^"\\\\]|\\\\.)*)"|\'([^\']*)\'/s',
                static function (array $quoted): string {
                    return $quoted[2] ?? (string) preg_replace('/\\\\(["\\\\])/', '$1', $quoted[1]);
                },
                $word
            );
        }, $words[0]);
    }
}
