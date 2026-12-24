<?php

declare(strict_types=1);

namespace App\Http\Requests\XrayCustomConfig;

use App\DTOs\XrayCustomConfig\DeleteXrayCustomConfigData;
use App\Http\Requests\DataFormRequest;
use App\Models\XrayCustomConfig;

final class DeleteXrayCustomConfigRequest extends DataFormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->is_admin;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    protected function laravelData(): string
    {
        return DeleteXrayCustomConfigData::class;
    }

    /** @return array<string, mixed> */
    protected function additionalDtoData(): array
    {
        /** @var XrayCustomConfig $config */
        $config = $this->route('xrayCustomConfig');

        return ['xray_custom_config_id' => (int) $config->getKey()];
    }
}
