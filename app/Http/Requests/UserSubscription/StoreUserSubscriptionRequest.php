<?php

declare(strict_types=1);

namespace App\Http\Requests\UserSubscription;

use App\DTOs\UserSubscription\UserSubscriptionGrantData;
use App\Http\Requests\DataFormRequest;

final class StoreUserSubscriptionRequest extends DataFormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->is_admin;
    }

    public function rules(): array
    {
        return [
            'user_id' => ['required', 'integer', 'min:1'],
            'days' => ['required', 'integer', 'min:1', 'max:3650'],
        ];
    }

    protected function laravelData(): string
    {
        return UserSubscriptionGrantData::class;
    }
}
