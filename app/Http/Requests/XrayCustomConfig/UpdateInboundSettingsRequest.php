<?php

declare(strict_types=1);

namespace App\Http\Requests\XrayCustomConfig;

use App\DTOs\XrayCustomConfig\InboundSettingsData;
use App\Http\Requests\DataFormRequest;

final class UpdateInboundSettingsRequest extends DataFormRequest
{
    protected function laravelData(): string
    {
        return InboundSettingsData::class;
    }

    public function rules(): array
    {
        return [
            'is_active' => ['required', 'boolean'],
            'is_public' => ['required', 'boolean'],
            'is_visible_in_connect' => ['required', 'boolean'],
            'is_visible_in_connect_v2' => ['required', 'boolean'],
        ];
    }
}
