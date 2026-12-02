<?php

declare(strict_types=1);

namespace App\Support;

final class XrayRuleMatchers
{
    /**
     * @param  array<string, mixed>  $rule
     * @return array<string, mixed>
     */
    public static function sort(array $rule): array
    {
        foreach (['domain', 'ip', 'protocol'] as $matcher) {
            $values = $rule[$matcher] ?? null;
            if (is_array($values) && array_is_list($values) && array_all($values, static fn (mixed $value): bool => is_string($value))) {
                sort($values, SORT_STRING | SORT_FLAG_CASE);
                $rule[$matcher] = $values;
            }
        }

        return $rule;
    }
}
