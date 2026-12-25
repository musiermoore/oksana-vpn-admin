<?php

declare(strict_types=1);

namespace App\Http\Requests\Geodata;

use App\DTOs\Geodata\GeodataBuilderData;
use App\Http\Requests\DataFormRequest;
use App\Services\Geodata\GeodataSources;
use Illuminate\Validation\Rule;

final class SaveGeodataBuilderRequest extends DataFormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->is_admin;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'auto_update' => ['required', 'boolean'],
            'sources' => ['present', 'array', 'max:4'],
            'sources.*.key' => ['required', 'distinct', Rule::in(array_keys(GeodataSources::CATALOG))],
            'sources.*.categories' => ['nullable', 'string', 'max:12000'],
            'categories' => ['present', 'array', 'max:100'],
            'categories.*.kind' => ['required', Rule::in(['geosite', 'geoip'])],
            'categories.*.name' => ['required', 'string', 'max:64', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/D'],
            'categories.*.rules' => ['required', 'string', 'max:100000'],
        ];
    }

    protected function laravelData(): string
    {
        return GeodataBuilderData::class;
    }
}
