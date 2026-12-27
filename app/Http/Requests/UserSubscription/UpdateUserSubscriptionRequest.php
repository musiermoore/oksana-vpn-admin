<?php

declare(strict_types=1);

namespace App\Http\Requests\UserSubscription;

use App\DTOs\UserSubscription\UserSubscriptionUpdateData;
use App\Http\Requests\DataFormRequest;

class UpdateUserSubscriptionRequest extends DataFormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->is_admin;
    }

    public function rules(): array
    {
        return [
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ];
    }

    protected function laravelData(): string
    {
        return UserSubscriptionUpdateData::class;
    }
}
