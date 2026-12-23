<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use App\DTOs\User\UserData;
use App\Http\Requests\DataFormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends DataFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'telegram' => ['nullable', 'string', 'max:255',
                Rule::prohibitedIf(fn (): bool => (bool) $this->route('user')?->is_free_source_user)],
            'description' => ['nullable', 'string'],
            'join_at' => ['required', 'date'],
            'is_active' => ['required', 'boolean'],
            'max_devices' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'traffic_limit_bytes' => ['nullable', 'integer', 'min:0'],
            'subscription_expires_at' => ['nullable', 'date'],
        ];
    }

    protected function laravelData(): string
    {
        return UserData::class;
    }
}
