<?php

declare(strict_types=1);

namespace App\Services\Geodata;

use RuntimeException;

final class GeodataCompiler
{
    public function __construct(
        private readonly GeodataWire $wire,
        private readonly GeodataSources $sources,
    ) {}

    public function compile(array $selections, array $definitions): array
    {
        [$data, $provenance] = $this->inherit($selections);
        foreach (['geosite', 'geoip'] as $kind) {
            $data[$kind] = $this->custom($data[$kind], $definitions, $kind);
        }
        $files = [];
        $counts = [];
        $hashes = [];
        foreach ($data as $kind => $categories) {
            if ($categories !== []) {
                $files[$kind.'.dat'] = $this->wire->encode($categories);
                $counts[$kind] = $this->counts($categories);
                $hashes[$kind] = array_change_key_case(array_map(static fn (string $entry): string => hash('sha256', $entry), $categories));
            }
        }
        if ($files === []) {
            throw new RuntimeException('Добавьте источник или собственную категорию.');
        }

        return ['files' => $files, 'manifest' => [
            'sources' => $provenance,
            'categories' => $counts,
            'category_hashes' => $hashes,
            'files' => array_map(static fn (string $bytes): array => ['sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes)], $files),
        ]];
    }

    public function inspectSource(string $key): array
    {
        $download = $this->sources->fetch($key);

        return [...$download['metadata'], 'available' => $this->counts($this->wire->decode($download['bytes']))];
    }

    private function inherit(array $selections): array
    {
        $data = ['geosite' => [], 'geoip' => []];
        $provenance = [];
        $selected = array_column($selections, null, 'key');
        // Registry order is deliberate: RoscomVPN wins name collisions.
        foreach (GeodataSources::CATALOG as $key => $source) {
            if (! isset($selected[$key])) {
                continue;
            }
            $download = $this->sources->fetch($key);
            $upstream = $this->wire->decode($download['bytes']);
            $names = $this->selectionNames($selected[$key]['categories'] ?? null);
            if ($names !== []) {
                $missing = array_diff($names, array_keys($upstream));
                if ($missing !== []) {
                    throw new RuntimeException('Нет категорий в '.$source['name'].': '.implode(', ', $missing));
                }
            }
            $chosen = $names === [] ? $upstream : array_intersect_key($upstream, array_fill_keys($names, true));
            $data[$source['kind']] += $chosen;
            $provenance[$key] = [...$download['metadata'], 'available' => $this->counts($upstream), 'selected' => array_keys($chosen)];
        }

        return [$data, $provenance];
    }

    private function selectionNames(?string $names): array
    {
        return array_values(array_unique(array_filter(preg_split('/[\s,]+/', strtoupper(trim($names ?? ''))) ?: [])));
    }

    private function counts(array $entries): array
    {
        $counts = [];
        foreach ($entries as $name => $entry) {
            $counts[strtolower((string) $name)] = count($this->wire->members($entry));
        }
        ksort($counts);

        return $counts;
    }

    private function custom(array $inherited, array $definitions, string $kind): array
    {
        $custom = [];
        foreach ($definitions as $definition) {
            if ($definition['kind'] !== $kind) {
                continue;
            }
            $name = strtoupper($definition['name']);
            if (isset($inherited[$name]) || isset($custom[$name])) {
                throw new RuntimeException('Имя уже существует: '.$kind.':'.strtolower($name));
            }
            $custom[$name] = $definition['rules'];
        }
        $result = $inherited;
        foreach (array_keys($custom) as $name) {
            $this->resolve((string) $name, $kind, $result, $custom, []);
        }

        return $result;
    }

    private function resolve(string $name, string $kind, array &$result, array $custom, array $stack): string
    {
        if (isset($result[$name])) {
            return $result[$name];
        }
        if (isset($stack[$name]) || ! isset($custom[$name])) {
            throw new RuntimeException('Циклическая или отсутствующая категория: '.$kind.':'.strtolower($name));
        }
        $stack[$name] = true;
        $members = [];
        foreach (preg_split('/\R/', $custom[$name]) ?: [] as $line) {
            $value = trim(explode('#', $line, 2)[0]);
            if ($value === '') {
                continue;
            }
            if (str_starts_with($value, 'include:')) {
                $included = $this->resolve(strtoupper(trim(substr($value, 8))), $kind, $result, $custom, $stack);
                $this->assertIncludable($kind, $included);
                foreach ($this->wire->members($included) as $member) {
                    $members[$member] = true;
                }
            } else {
                $member = $kind === 'geosite' ? $this->wire->domain($value) : $this->wire->cidr($value);
                $members[$member] = true;
            }
            if (count($members) > 250000) {
                throw new RuntimeException('Категория слишком большая: '.$name);
            }
        }

        return $result[$name] = $this->wire->category($name, array_keys($members));
    }

    private function assertIncludable(string $kind, string $entry): void
    {
        // Reverse-match IP lists are passed through as standalone upstream
        // categories; flattening them into a positive custom list changes meaning.
        if ($kind === 'geoip' && $this->wire->reverseMatch($entry)) {
            throw new RuntimeException('Нельзя включить инверсную IP-категорию в положительный список.');
        }
    }
}
