<?php

declare(strict_types=1);

namespace App\Http\Requests\XrayRouting;

use App\DTOs\XrayRouting\XraySiteRoutingData;
use App\Http\Requests\DataFormRequest;
use App\Models\XrayRouting;
use App\Support\XrayRuleMatchers;
use Illuminate\Validation\Validator;
use stdClass;

class SaveXraySiteRoutingRequest extends DataFormRequest
{
    protected function laravelData(): string
    {
        return XraySiteRoutingData::class;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'is_active' => ['required', 'boolean'],
            'routing_json' => ['required', 'string', 'json'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $json = $this->input('routing_json');
            $routing = is_string($json) ? json_decode($json) : null;
            if (! $routing instanceof stdClass || array_keys((array) $routing) !== ['rules']
                || ! is_array($routing->rules) || $routing->rules === []) {
                $validator->errors()->add('routing_json', 'Укажите JSON-объект с непустым массивом rules.');

                return;
            }

            if ($this->isManaged() && count($routing->rules) !== 1) {
                $validator->errors()->add('routing_json', 'Для правила подписок допустим один элемент в rules.');
            }

            foreach ($routing->rules as $index => $rule) {
                if (! $rule instanceof stdClass || ! $this->validTarget($rule)) {
                    $validator->errors()->add('routing_json', 'Укажите одно назначение для правила №'.($index + 1).'.');
                }
            }
        });
    }

    protected function dtoPayload(): array
    {
        $validated = $this->validated();

        return [
            'name' => $validated['name'],
            'is_active' => (bool) $validated['is_active'],
            'rules' => array_map(
                XrayRuleMatchers::sort(...),
                json_decode($validated['routing_json'], true, 512, JSON_THROW_ON_ERROR)['rules'],
            ),
        ];
    }

    private function validTarget(stdClass $rule): bool
    {
        $hasOutbound = property_exists($rule, 'outboundTag');
        $hasBalancer = property_exists($rule, 'balancerTag');
        if ($hasOutbound === $hasBalancer) {
            return false;
        }

        $tag = $rule->outboundTag ?? $rule->balancerTag ?? null;

        return is_string($tag) && trim($tag) !== ''
            && (! $this->isManaged() || ($hasOutbound && in_array($tag, ['direct', 'proxy', 'block'], true)));
    }

    private function isManaged(): bool
    {
        $routing = $this->route('xrayRouting');

        return $routing instanceof XrayRouting && $routing->outbound !== null;
    }
}
