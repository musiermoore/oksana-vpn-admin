<?php

declare(strict_types=1);

namespace App\DTOs\Subscription;

use App\DTOs\Data;

final class SubscriptionTypeData extends Data
{
    /**
     * @param array<int, array{source_type:string,source_id:int,sort_order:int,is_free?:bool,is_enabled?:bool}> $items
     */
    public function __construct(
        public string $name,
        public string $slug,
        public string $kind,
        public string $format,
        public bool $isActive,
        public bool $requiresUserToken,
        public bool $showExpiredPlaceholder,
        public array $items,
        public ?int $freeSourceUserId = null,
        public ?array $responseHeaders = null,
        public ?int $incyGeodataId = null,
    ) {}

    /** @return array{name:string,slug:string,kind:string,format:string,is_active:bool,requires_user_token:bool,show_expired_placeholder:bool,free_source_user_id:?int,incy_geodata_id:?int,response_headers?:array} */
    public function toModelAttributes(): array
    {
        return [
            'free_source_user_id' => $this->freeSourceUserId,
            'incy_geodata_id' => $this->incyGeodataId,
            'name' => $this->name,
            'slug' => $this->slug,
            'kind' => $this->kind,
            'format' => $this->format,
            'is_active' => $this->isActive,
            'requires_user_token' => $this->requiresUserToken,
            'show_expired_placeholder' => $this->showExpiredPlaceholder,
            ...($this->responseHeaders !== null ? ['response_headers' => $this->responseHeaders] : []),
        ];
    }
}
