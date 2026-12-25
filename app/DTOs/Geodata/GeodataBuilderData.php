<?php

declare(strict_types=1);

namespace App\DTOs\Geodata;

use App\DTOs\Data;

final class GeodataBuilderData extends Data
{
    public function __construct(
        public string $name,
        public ?string $description,
        public array $sources,
        public array $categories,
        public bool $autoUpdate,
    ) {}

    public function attributes(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'sources' => $this->sources,
            'categories' => $this->categories,
            'auto_update' => $this->autoUpdate,
        ];
    }
}
