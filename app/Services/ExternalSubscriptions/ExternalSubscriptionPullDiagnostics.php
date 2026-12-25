<?php

declare(strict_types=1);

namespace App\Services\ExternalSubscriptions;

final class ExternalSubscriptionPullDiagnostics
{
    public ?int $httpStatus = null;

    public string $format = 'uri';

    /** @var list<array{position: int, name: string|null, protocol: string|null, reason: string}> */
    private array $skipped = [];

    public function skipUri(string $url, int $position, string $reason): void
    {
        $parts = explode('#', $url, 2);
        preg_match('/^([a-z][a-z0-9+.-]{0,24}):\/\//i', $url, $scheme);
        $this->skip($position, isset($parts[1]) ? rawurldecode($parts[1]) : null, $scheme[1] ?? null, $reason);
    }

    public function skipJson(mixed $profile, int $position, string $reason): void
    {
        $name = is_array($profile) ? ($profile['remarks'] ?? null) : null;
        $protocol = 'json';
        $outbounds = is_array($profile) && is_array($profile['outbounds'] ?? null) ? $profile['outbounds'] : [];
        foreach ($outbounds as $outbound) {
            $candidate = is_array($outbound) ? ($outbound['protocol'] ?? null) : null;
            if (is_string($candidate) && preg_match('/^[a-z][a-z0-9+.-]{0,24}$/i', $candidate)
                && ! in_array(strtolower($candidate), ['freedom', 'blackhole', 'dns', 'direct', 'block'], true)) {
                $protocol = $candidate;
                break;
            }
        }
        $this->skip($position, $name, $protocol, $reason);
    }

    private function skip(int $position, mixed $name, ?string $protocol, string $reason): void
    {
        // Never expose the raw URI/JSON, credentials, or query parameters in diagnostics.
        $label = is_string($name) && mb_check_encoding($name, 'UTF-8') ? trim($name) : '';
        if (preg_match('/:\/\/|[\x00-\x1f\x7f]|[?=&@]/u', $label)) {
            $label = '';
        }

        $this->skipped[] = [
            'position' => $position,
            'name' => $label !== '' ? mb_substr($label, 0, 120) : null,
            'protocol' => $protocol !== null ? strtolower($protocol) : null,
            'reason' => $reason,
        ];
    }

    /** @return array{source: array{http_status: int|null, format: string, candidates: int}, skipped: array} */
    public function summary(int $recognized): array
    {
        $skipped = $this->skipped;
        usort($skipped, fn (array $a, array $b): int => $a['position'] <=> $b['position']);

        return [
            'source' => [
                'http_status' => $this->httpStatus,
                'format' => $this->format,
                'candidates' => $recognized + count($skipped),
            ],
            'skipped' => $skipped,
        ];
    }
}
