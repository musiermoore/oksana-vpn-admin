<?php

declare(strict_types=1);

namespace App\Services\Crud;

use App\DTOs\XrayCustomConfig\DeleteXrayCustomConfigData;
use App\Models\XrayCustomConfig;
use App\Repositories\XrayCustomConfigDeletionRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class XrayCustomConfigDeletionService
{
    public function __construct(private readonly XrayCustomConfigDeletionRepository $configs) {}

    public function delete(DeleteXrayCustomConfigData $data): void
    {
        DB::transaction(function () use ($data): void {
            $config = $this->configs->lockForDeletion($data->xrayCustomConfigId);
            $this->ensureUnused($config);
            $this->configs->delete($config);
        });
    }

    private function ensureUnused(XrayCustomConfig $config): void
    {
        if ($this->configs->usedInSubscriptions($config)) {
            throw ValidationException::withMessages([
                'configuration' => 'Конфигурация используется в подписках. Сначала уберите её из всех списков наполнения подписок.',
            ]);
        }

        if ($this->configs->hasUserAssignments($config)) {
            throw ValidationException::withMessages([
                'configuration' => 'Конфигурация назначена пользователям. Отключите профиль вместо удаления, чтобы сохранить назначения и историю цен.',
            ]);
        }

        if ($config->is_active && $config->include_in_legacy && $config->configuration_type === 'custom' && $config->output_format === 'json') {
            throw ValidationException::withMessages([
                'configuration' => 'Конфигурация включена в старую выдачу. Сначала отключите профиль.',
            ]);
        }
    }
}
