<?php

declare(strict_types=1);

namespace App\Http\Requests\XrayCustomConfig;

use App\DTOs\XrayCustomConfig\XrayCustomConfigData;
use App\Enums\XrayBalancerStrategy;
use App\Http\Requests\DataFormRequest;
use App\Models\SubscriptionTypeItem;
use App\Models\XrayCustomConfig;
use App\Models\XrayRouting;
use App\Services\Subscriptions\ConfigurationProtocol;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateXrayCustomConfigRequest extends DataFormRequest
{
    protected function laravelData(): string
    {
        return XrayCustomConfigData::class;
    }

    protected function prepareForValidation(): void
    {
        $filteredIds = [];
        foreach ([
            'proxy_ids' => 'proxies',
            'external_subscription_ids' => 'vless_external_subscriptions',
        ] as $field => $table) {
            $ids = $this->input($field, []);
            if (is_array($ids)) {
                $filteredIds[$field] = $this->removeMissingIds($ids, $table);
            }
        }

        $protocols = $this->input('protocols');
        if (is_array($protocols)) {
            $filteredIds['protocols'] = array_map(fn ($value) => is_string($value)
                ? ConfigurationProtocol::normalize($value) : $value, $protocols);
        }

        $this->merge($filteredIds);
    }

    /**
     * @param array<int, mixed> $ids
     * @return array<int, mixed>
     */
    private function removeMissingIds(array $ids, string $table): array
    {
        $idsToCheck = array_values(array_unique(array_map(
            'intval',
            array_filter($ids, self::isPositiveIntegerId(...)),
        )));

        $existingIds = DB::table($table)
            ->whereIn('id', $idsToCheck)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        return array_values(array_filter(
            $ids,
            static fn (mixed $id): bool => ! self::isPositiveIntegerId($id)
                || in_array((int) $id, $existingIds, true),
        ));
    }

    private static function isPositiveIntegerId(mixed $id): bool
    {
        return (is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0;
    }

    public function rules(): array
    {
        $configId = $this->route('xrayCustomConfig')?->id;

        return [
            'configuration_type' => ['sometimes', Rule::in(XrayCustomConfig::TYPES)],
            'output_format' => ['sometimes', Rule::in(XrayCustomConfig::FORMATS)],
            'preserve_source_json' => ['sometimes', 'boolean'],
            'protocols' => ['sometimes', 'array', 'max:32'],
            'protocols.*' => ['required', 'string', 'distinct', 'regex:/^[a-z0-9][a-z0-9_-]{0,31}$/'],
            'external_mode' => ['sometimes', Rule::in(XrayCustomConfig::EXTERNAL_MODES)],
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'alpha_dash', Rule::unique('xray_custom_configs', 'slug')->ignore($configId)],
            'description' => ['nullable', 'string', 'max:1000'],
            'subtitle' => ['nullable', 'string', 'max:500'],
            'dns_settings_id' => ['nullable', 'integer', Rule::exists('xray_routing_dns_settings', 'id')],
            'geodata_id' => ['nullable', 'integer', Rule::exists('xray_routing_geodata', 'id')],
            'geodata_by_client' => ['nullable', 'array'],
            'geodata_by_client.*' => ['nullable', 'integer', Rule::exists('xray_routing_geodata', 'id')],
            'xray_inbound_ids' => ['present', 'array'],
            'xray_inbound_ids.*' => ['integer', Rule::exists('xray_inbounds', 'id')],
            'external_subscription_config_ids' => ['present', 'array'],
            'external_subscription_config_ids.*' => ['integer', Rule::exists('vless_external_subscription_configs', 'id')],
            'external_subscription_ids' => ['present', 'array'],
            'external_subscription_ids.*' => ['integer', Rule::exists('vless_external_subscriptions', 'id')],
            'proxy_ids' => ['present', 'array'],
            'proxy_ids.*' => ['integer', Rule::exists('proxies', 'id')],
            'site_routing_ids' => ['present', 'array'],
            'site_routing_ids.*' => ['integer', Rule::exists('xray_routings', 'id')],
            'base_settings_json' => ['required', 'string', 'json'],
            'outbound_groups_json' => ['required', 'string', 'json'],
            'user_ids' => ['sometimes', 'array'],
            'user_ids.*' => ['integer', Rule::exists('users', 'id')],
            'is_active' => ['required', 'boolean'],
            'is_public' => ['sometimes', 'boolean'],
            'is_free' => ['sometimes', 'boolean'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:1000000'],
            'group_id' => ['nullable', 'integer', Rule::exists('config_groups', 'id')],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! is_array(json_decode((string) $this->input('base_settings_json'), true))) {
                $validator->errors()->add('base_settings_json', 'Основные настройки должны быть объектом JSON.');
            }
            $groups = json_decode((string) $this->input('outbound_groups_json'), true);
            if (! is_array($groups)) {
                $validator->errors()->add('outbound_groups_json', 'Значение должно быть массивом JSON.');

                return;
            }

            $this->validateConfigurationType($validator, $groups);

            foreach ($groups as $index => $group) {
                if (! is_array($group) || ! in_array(
                    $group['strategy'] ?? null,
                    array_map(static fn (XrayBalancerStrategy $strategy): string => $strategy->value, XrayBalancerStrategy::cases()),
                    true,
                )) {
                    $validator->errors()->add("outbound_groups_json.{$index}", 'Для каждой группы выберите поддерживаемую стратегию балансировки.');
                }
            }
        });
    }

    private function validateConfigurationType(Validator $validator, array $groups): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $config = $this->route('xrayCustomConfig');
        $type = $this->input('configuration_type', $config?->configuration_type ?? 'custom');
        $format = $this->input('output_format', $config?->output_format ?? 'json');
        $preserve = $this->boolean('preserve_source_json', (bool) ($config?->preserve_source_json ?? false));
        if ($config && $config->include_in_legacy && $config->configuration_type !== $type) {
            $validator->errors()->add('configuration_type', 'Профиль используется в старой выдаче. Его внутренний тип должен остаться прежним.');
        }

        $this->validateSources($validator, $type);
        $this->validateOutputMode($validator, $type, $format, $preserve, $groups);
        $this->validateFormatUsage($validator, $config, $format);
        $this->validateExternalMode($validator, $type, $format, $preserve, $groups);
    }

    private function validateSources(Validator $validator, string $type): void
    {
        $counts = [
            'inbound' => count($this->input('xray_inbound_ids', [])),
            'proxy' => count($this->input('proxy_ids', [])),
            'external_subscription' => count($this->input('external_subscription_ids', [])),
        ];

        if ($type !== 'custom' && (($counts[$type] ?? 0) !== 1 || array_sum($counts) !== 1
            || $this->input('external_subscription_config_ids', []) !== [])) {
            $validator->errors()->add('configuration_type', 'Выберите ровно один существующий источник указанного типа.');
        }
        if ($type === 'inbound' && DB::table('xray_inbounds')->whereIn('id', $this->input('xray_inbound_ids', []))
            ->whereNotNull('deleted_at')->exists()) {
            $validator->errors()->add('configuration_type', 'Инбаунд больше недоступен. Выберите синхронизированный инбаунд.');
        }

    }

    private function validateOutputMode(Validator $validator, string $type, string $format, bool $preserve, array $groups): void
    {
        if ($preserve && ($type !== 'external_subscription' || $format !== 'json')) {
            $validator->errors()->add('preserve_source_json', 'Исходный JSON можно сохранить только у внешней подписки в формате JSON.');
        }
        if ($format === 'uri' || $preserve) {
            $base = json_decode((string) $this->input('base_settings_json'), true);
            if ($groups !== [] || $this->input('site_routing_ids', []) !== [] || $base !== []
                || $this->filled('dns_settings_id') || $this->filled('geodata_id')
                || collect($this->input('geodata_by_client', []))->filter()->isNotEmpty()) {
                $validator->errors()->add('output_format', 'Для этого режима нельзя задавать собственный роутинг, DNS, геоданные или балансировку.');
            }
        }

    }

    private function externalMode(string $type, array $groups): string
    {
        if ($type !== 'external_subscription') {
            return 'per_node';
        }

        return $this->input('external_mode', $groups !== [] ? 'combined'
            : ($this->route('xrayCustomConfig')?->external_mode ?? 'per_node'));
    }

    private function validateExternalMode(Validator $validator, string $type, string $format, bool $preserve, array $groups): void
    {
        $mode = $this->externalMode($type, $groups);
        if ($mode === 'combined' && ($format !== 'json' || $preserve)) {
            $validator->errors()->add('external_mode', 'Объединение требует JSON и собственных правил.');
        }

        if ($type !== 'external_subscription' || $mode !== 'per_node') {
            return;
        }

        if ($groups !== []) {
            $validator->errors()->add('outbound_groups_json', 'Группы балансировки доступны только при объединении подписки.');
        }
        foreach (XrayRouting::query()->whereIn('id', $this->input('site_routing_ids', []))->get() as $routing) {
            if ($routing->outbound === null && collect($routing->rules)->contains(fn ($rule) => is_array($rule) && isset($rule['balancerTag']))) {
                $validator->errors()->add('site_routing_ids', 'Правило балансировки нельзя применить к отдельным конфигам.');
                break;
            }
        }
    }

    private function validateFormatUsage(Validator $validator, ?XrayCustomConfig $config, string $format): void
    {
        if ($config && $config->output_format !== $format && SubscriptionTypeItem::query()
            ->where('source_type', SubscriptionTypeItem::SOURCE_XRAY_CUSTOM_CONFIG)
            ->where('source_id', $config->id)->where('is_enabled', true)
            ->whereHas('subscriptionType', fn ($query) => $query->where('format', '!=', $format))->exists()) {
            $validator->errors()->add('output_format', 'Сначала отключите профиль в подписках с несовместимым форматом.');
        }
    }

    protected function dtoPayload(): array
    {
        $validated = $this->validated();

        return [
            'external_mode' => $this->externalMode($validated['configuration_type'] ?? $this->route('xrayCustomConfig')?->configuration_type ?? 'custom', json_decode($validated['outbound_groups_json'], true, 512, JSON_THROW_ON_ERROR)),
            'protocols' => array_values($validated['protocols'] ?? $this->route('xrayCustomConfig')?->protocols ?? []),
            'include_in_legacy' => $this->route('xrayCustomConfig')?->include_in_legacy ?? ! array_key_exists('configuration_type', $validated),
            'configuration_type' => $validated['configuration_type'] ?? $this->route('xrayCustomConfig')?->configuration_type ?? 'custom',
            'output_format' => $validated['output_format'] ?? $this->route('xrayCustomConfig')?->output_format ?? 'json',
            'preserve_source_json' => $validated['preserve_source_json'] ?? $this->route('xrayCustomConfig')?->preserve_source_json ?? false,
            'name' => $validated['name'],
            'slug' => $validated['slug'],
            'description' => $validated['description'] ?? null,
            'subtitle' => $validated['subtitle'] ?? null,
            'dns_settings_id' => isset($validated['dns_settings_id']) ? (int) $validated['dns_settings_id'] : null,
            'geodata_id' => isset($validated['geodata_id']) ? (int) $validated['geodata_id'] : null,
            'geodata_by_client' => collect($validated['geodata_by_client'] ?? [])
                ->only(['incy', 'happ', 'v2raytun', 'other'])
                ->map(static fn (mixed $id): ?int => $id === null ? null : (int) $id)
                ->all(),
            'xray_inbound_ids' => $this->ids($validated['xray_inbound_ids'] ?? []),
            'external_subscription_config_ids' => $this->ids($validated['external_subscription_config_ids'] ?? []),
            'external_subscription_ids' => $this->ids($validated['external_subscription_ids'] ?? []),
            'proxy_ids' => $this->ids($validated['proxy_ids'] ?? []),
            'site_routing_ids' => $this->ids($validated['site_routing_ids'] ?? []),
            'base_settings' => json_decode((string) $validated['base_settings_json'], true, 512, JSON_THROW_ON_ERROR),
            'outbound_groups' => json_decode((string) $validated['outbound_groups_json'], true, 512, JSON_THROW_ON_ERROR),
            'user_ids' => array_key_exists('user_ids', $validated)
                ? $this->ids($validated['user_ids'])
                : $this->existingUserIds(),
            'is_active' => (bool) $validated['is_active'],
            'is_public' => array_key_exists('is_public', $validated)
                ? (bool) $validated['is_public']
                : (bool) ($this->route('xrayCustomConfig')?->is_public ?? true),
            'is_free' => array_key_exists('is_free', $validated)
                ? (bool) $validated['is_free']
                : (bool) ($this->route('xrayCustomConfig')?->is_free ?? false),
            'sort_order' => (int) $validated['sort_order'],
            'group_id' => isset($validated['group_id']) ? (int) $validated['group_id'] : null,
        ];
    }

    private function ids(array $ids): array
    {
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** @return array<int, int> */
    private function existingUserIds(): array
    {
        $config = $this->route('xrayCustomConfig');

        return $config instanceof \App\Models\XrayCustomConfig
            ? $config->userAssignments()->pluck('user_id')->map(static fn ($id): int => (int) $id)->all()
            : [];
    }
}
