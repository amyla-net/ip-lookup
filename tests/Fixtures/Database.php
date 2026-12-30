<?php

declare(strict_types=1);

namespace Tests\Fixtures;

/** Synthetic two-record MMDB v2. A missing second record leaves the range unmapped. */
final class Database
{
    public static function bytes(array $first, ?array $second, string $type = 'Example-City', int $builtAt = 1767225600, int $prefixLength = 101): string
    {
        $data = self::encode($first);
        // ::/101 selects 1.1.1.1 but excludes 8.8.8.8. ::/96 selects all IPv4 addresses.
        $count = $prefixLength;
        $left = $count + 16;
        $right = $second === null ? $count : $left + strlen($data);
        $tree = '';
        for ($i = 1; $i <= $count; $i++) {
            $tree .= pack('CnCn', 0, $i === $count ? $left : $i, 0, $right);
        }

        return $tree.str_repeat("\0", 16).$data.($second === null ? '' : self::encode($second))
            ."\xab\xcd\xefMaxMind.com"
            ."\xe9".self::encode('node_count')."\xc1".chr($count)
            .self::encode('record_size')."\xa1\x18".self::encode('ip_version')."\xa1\x06"
            .self::encode('database_type').self::encode($type)
            .self::encode('binary_format_major_version')."\xa1\x02"
            .self::encode('binary_format_minor_version')."\xa1\x00"
            .self::encode('build_epoch')."\x04\x02".pack('N', $builtAt)
            .self::encode('languages').self::encode(['en'])
            .self::encode('description').self::encode(['en' => 'Synthetic data']);
    }

    /** Only the short strings, uint32 values, lists and maps needed in these fixtures. */
    private static function encode(string|int|array $value): string
    {
        if (is_string($value)) {
            $size = strlen($value);

            return ($size < 29 ? chr(0x40 + $size) : "\x5d".chr($size - 29)).$value;
        }
        if (is_int($value)) {
            return "\xc4".pack('N', $value);
        }

        $list = array_is_list($value);
        $bytes = $list ? chr(count($value))."\x04" : chr(0xE0 + count($value));
        foreach ($value as $key => $item) {
            $bytes .= ($list ? '' : self::encode($key)).self::encode($item);
        }

        return $bytes;
    }
}
