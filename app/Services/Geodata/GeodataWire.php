<?php

declare(strict_types=1);

namespace App\Services\Geodata;

use Generator;
use RuntimeException;

/**
 * Xray geodat.proto wire format. Keep upstream category messages unchanged,
 * including domain attributes and GeoIP reverse_match.
 */
final class GeodataWire
{
    public function decode(string $bytes): array
    {
        $categories = [];
        foreach ($this->fields($bytes) as [$number, $wire, $entry]) {
            if ($number !== 1 || $wire !== 2) {
                throw new RuntimeException('Некорректный формат DAT.');
            }
            $name = $this->name($entry);
            if (isset($categories[$name]) || $this->members($entry) === []) {
                throw new RuntimeException('Пустая или повторяющаяся категория: '.$name);
            }
            $categories[$name] = $entry;
        }
        if ($categories === []) {
            throw new RuntimeException('Пустой DAT-файл.');
        }

        return $categories;
    }

    public function encode(array $categories): string
    {
        ksort($categories, SORT_STRING);

        return implode('', array_map(fn (string $entry): string => $this->blob(1, $entry), $categories));
    }

    public function category(string $name, array $members): string
    {
        $this->assertName($name);
        $members = array_values(array_unique($members, SORT_STRING));
        sort($members, SORT_STRING);
        if ($members === []) {
            throw new RuntimeException('Пустая категория: '.$name);
        }

        return $this->blob(1, $name).implode('', array_map(fn (string $item): string => $this->blob(2, $item), $members));
    }

    public function members(string $entry): array
    {
        $items = [];
        foreach ($this->fields($entry) as [$number, $wire, $value]) {
            if ($number === 2 && $wire === 2) {
                $items[] = $value;
            }
        }

        return $items;
    }

    public function reverseMatch(string $entry): bool
    {
        foreach ($this->fields($entry) as [$number, $wire, $value]) {
            if ($number === 3 && $wire === 0 && $value !== 0) {
                return true;
            }
        }

        return false;
    }

    public function domain(string $rule): string
    {
        [$type, $value] = array_pad(explode(':', $rule, 2), 2, null);
        if ($value === null) {
            $value = $type;
            $type = 'domain';
        }
        $value = trim($value);
        if (in_array($type, ['keyword', 'regexp'], true)) {
            if ($value === '' || strlen($value) > 512 || preg_match('/[\x00-\x1f]/', $value)) {
                throw new RuntimeException('Некорректное доменное правило: '.$rule);
            }

            return $this->integer(1, $type === 'keyword' ? 0 : 1).$this->blob(2, $value);
        }
        $value = strtolower($value);
        if (! in_array($type, ['domain', 'full'], true)
            || strlen($value) > 253
            || ! str_contains($value, '.')
            || filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || filter_var($value, FILTER_VALIDATE_IP) !== false) {
            throw new RuntimeException('Некорректное доменное правило: '.$rule);
        }

        return $this->integer(1, $type === 'domain' ? 2 : 3).$this->blob(2, $value);
    }

    public function cidr(string $rule): string
    {
        [$ip, $prefix] = array_pad(explode('/', $rule, 2), 2, null);
        $packed = filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;
        if ($packed === false || $prefix === null || ! ctype_digit($prefix) || (int) $prefix > strlen($packed) * 8) {
            throw new RuntimeException('Некорректный CIDR: '.$rule);
        }
        $length = (int) $prefix;
        for ($i = 0; $i < strlen($packed); $i++) {
            $bits = max(0, min(8, $length - $i * 8));
            $mask = (0xff << (8 - $bits)) & 0xff;
            if ((ord($packed[$i]) & $mask) !== ord($packed[$i])) {
                throw new RuntimeException('CIDR должен содержать адрес сети: '.$rule);
            }
        }

        return $this->blob(1, $packed).$this->integer(2, $length);
    }

    /** @return list<string> */
    public function domainRules(string $entry): array
    {
        return array_map(function (string $member): string {
            $type = 0;
            $value = '';
            foreach ($this->fields($member) as [$number, $wire, $field]) {
                if ($number === 1 && $wire === 0) {
                    $type = $field;
                } elseif ($number === 2 && $wire === 2) {
                    $value = $field;
                }
            }
            $prefix = match ($type) {
                0 => 'keyword:', 1 => 'regexp:', 2 => 'domain:', 3 => 'full:',
                default => throw new RuntimeException('Неподдерживаемый тип домена DAT.'),
            };
            if ($value === '') {
                throw new RuntimeException('Пустой домен DAT.');
            }

            return $prefix.$value;
        }, $this->members($entry));
    }

    /** @return list<string> */
    public function cidrRules(string $entry): array
    {
        if ($this->reverseMatch($entry)) {
            throw new RuntimeException('Инверсный GeoIP нельзя развернуть в обычные CIDR.');
        }

        return array_map(function (string $member): string {
            $ip = '';
            $prefix = 0;
            foreach ($this->fields($member) as [$number, $wire, $field]) {
                if ($number === 1 && $wire === 2) {
                    $ip = $field;
                } elseif ($number === 2 && $wire === 0) {
                    $prefix = $field;
                }
            }
            if (! in_array(strlen($ip), [4, 16], true) || $prefix < 0 || $prefix > strlen($ip) * 8) {
                throw new RuntimeException('Некорректный CIDR DAT.');
            }

            return inet_ntop($ip).'/'.$prefix;
        }, $this->members($entry));
    }

    public function name(string $entry): string
    {
        $names = [];
        foreach ($this->fields($entry) as [$number, $wire, $value]) {
            if ($number === 1 && $wire === 2) {
                $names[] = strtoupper($value);
            }
        }
        if (count($names) !== 1) {
            throw new RuntimeException('Некорректное имя категории DAT.');
        }
        $this->assertName($names[0]);

        return $names[0];
    }

    private function assertName(string $name): void
    {
        if (! preg_match('/^[A-Z0-9][A-Z0-9_!.\-]{0,127}$/D', $name)) {
            throw new RuntimeException('Недопустимое имя категории: '.$name);
        }
    }

    private function fields(string $bytes): Generator
    {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            $key = $this->readVarint($bytes, $offset);
            $number = $key >> 3;
            $wire = $key & 7;
            if ($number < 1) {
                throw new RuntimeException('Некорректное поле protobuf.');
            }
            if ($wire === 0) {
                yield [$number, $wire, $this->readVarint($bytes, $offset)];

                continue;
            }
            $size = match ($wire) {
                1 => 8,
                2 => $this->readVarint($bytes, $offset),
                5 => 4,
                default => throw new RuntimeException('Неподдерживаемый тип поля protobuf.'),
            };
            if ($size < 0 || $size > $length - $offset) {
                throw new RuntimeException('Неполный DAT-файл.');
            }
            yield [$number, $wire, substr($bytes, $offset, $size)];
            $offset += $size;
        }
    }

    private function readVarint(string $bytes, int &$offset): int
    {
        $value = 0;
        for ($shift = 0; $shift <= 63; $shift += 7) {
            if ($offset >= strlen($bytes)) {
                break;
            }
            $byte = ord($bytes[$offset++]);
            if ($shift === 63 && ($byte & 0xfe) !== 0) {
                break;
            }
            $value |= ($byte & 127) << $shift;
            if (($byte & 128) === 0) {
                return $value;
            }
        }

        throw new RuntimeException('Некорректная длина protobuf.');
    }

    private function blob(int $number, string $value): string
    {
        return $this->varint(($number << 3) | 2).$this->varint(strlen($value)).$value;
    }

    private function integer(int $number, int $value): string
    {
        return $this->varint($number << 3).$this->varint($value);
    }

    private function varint(int $number): string
    {
        $bytes = '';
        while ($number >= 128) {
            $bytes .= chr(($number & 127) | 128);
            $number >>= 7;
        }

        return $bytes.chr($number);
    }
}
