<?php

declare(strict_types=1);

namespace App\Http\Requests\HealthCheck;

use App\DTOs\HealthCheck\UpdateSubscriptionHealthTestsData;
use App\Http\Requests\DataFormRequest;
use App\Services\SubscriptionHealthTests;

final class UpdateSubscriptionHealthTestsRequest extends DataFormRequest
{
    protected function laravelData(): string
    {
        return UpdateSubscriptionHealthTestsData::class;
    }

    public function rules(): array
    {
        return [
            'profile_key' => ['nullable', 'regex:/^[0-9a-f]{64}$/'],
            'inherit' => ['sometimes', 'boolean'],
            ...($this->boolean('inherit') ? [] : SubscriptionHealthTests::rules('tests')),
        ];
    }
}
