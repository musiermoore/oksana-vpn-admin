<?php

declare(strict_types=1);

namespace App\Http\Requests\VlessExternalSubscription;

use App\DTOs\VlessExternalSubscription\VlessExternalSubscriptionData;
use App\Enums\ExternalSubscriptionGeodataSource;
use App\Enums\ExternalSubscriptionSourceFormat;
use App\Http\Requests\DataFormRequest;
use App\Models\VlessExternalSubscription;
use App\Services\ExternalSubscriptions\ExternalSubscriptionNameFilter;
use Illuminate\Validation\Rule;

class StoreVlessExternalSubscriptionRequest extends DataFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'subtitle' => ['nullable', 'string', 'max:500'],
            'type' => ['required', 'string', Rule::in([
                VlessExternalSubscription::TYPE_SUBSCRIPTION,
                VlessExternalSubscription::TYPE_DIRECT,
            ])],
            'source_format' => ['required', Rule::enum(ExternalSubscriptionSourceFormat::class)],
            'source_url' => ['required', 'string'],
            'fetch_server_id' => ['nullable', 'integer', Rule::exists('servers', 'id')->whereNull('deleted_at')],
            'filter_pattern' => [
                'nullable',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && ! ExternalSubscriptionNameFilter::isValid($value)) {
                        $fail('The filter pattern must be a valid regular expression.');
                    }
                },
            ],
            'except_pattern' => [
                'nullable',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && ! ExternalSubscriptionNameFilter::isValid($value)) {
                        $fail('The exclusion pattern must be a valid regular expression.');
                    }
                },
            ],
            'connect_name_prefix' => ['nullable', 'string', 'max:255'],
            'geodata_source' => ['required', Rule::enum(ExternalSubscriptionGeodataSource::class)],
            'geodata_id' => ['required_if:geodata_source,admin', 'nullable', 'integer', Rule::exists('xray_routing_geodata', 'id')],
            'group_id' => ['nullable', 'integer', Rule::exists('config_groups', 'id')],
            'include_in_main_subscription' => ['required', 'boolean'],
            'include_in_whitelist' => ['required', 'boolean'],
            'include_in_connect_v2' => ['required', 'boolean'],
            'is_free' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
            'is_ready' => ['required', 'boolean'],
            'health_check_enabled' => ['required', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $subscription = $this->route('vlessExternalSubscription');

        $this->merge([
            'source_format' => $this->input('source_format', ExternalSubscriptionSourceFormat::Direct->value),
            'geodata_source' => $this->input('geodata_source', $subscription instanceof VlessExternalSubscription
                ? $subscription->geodata_source->value
                : ExternalSubscriptionGeodataSource::Source->value),
            'group_id' => $this->input('group_id') ?: null,
            'fetch_server_id' => $this->input('fetch_server_id') ?: null,
            'health_check_enabled' => $this->input('health_check_enabled', $subscription instanceof VlessExternalSubscription
                ? $subscription->health_check_enabled
                : false),
        ]);
    }

    protected function laravelData(): string
    {
        return VlessExternalSubscriptionData::class;
    }
}
