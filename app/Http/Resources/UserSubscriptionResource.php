<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserSubscriptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'start_date' => $this->start_date,
            'end_date' => $this->end_date,
            'price' => (float) $this->price,
            'source' => $this->source,
            'status' => match (true) {
                $this->start_date > today()->toDateString() => 'future',
                $this->end_date < today()->toDateString() => 'expired',
                default => 'active',
            },
            'is_active' => $this->start_date <= today()->toDateString() && $this->end_date >= today()->toDateString(),
            'user' => $this->user ? [
                'id' => $this->user->id,
                'full_name' => $this->user->full_name,
                'telegram' => $this->user->telegram,
                'is_active' => $this->user->is_active,
                'edit_url' => route('users.edit', $this->user),
            ] : null,
            'links' => [
                'edit' => route('subscriptions.edit', $this->resource),
            ],
        ];
    }
}
