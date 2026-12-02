<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\XrayRouting;
use App\Support\XrayRuleMatchers;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin XrayRouting */
class XraySiteRoutingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'is_active' => $this->is_active,
            'is_managed' => $this->outbound !== null,
            'routing' => [
                'rules' => array_map(
                    XrayRuleMatchers::sort(...),
                    $this->outbound === null ? $this->rules : [$this->resource->toXrayRule('direct', 'proxy', 'block')],
                ),
            ],
            'update_url' => route('xray-site-routings.update', $this->resource),
        ];
    }
}
