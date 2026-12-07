<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MarketActivityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_type' => $this->event_type,
            'event_at' => $this->event_at?->toIso8601String(),
            'market_id' => $this->market_id,
            'market_name' => $this->market?->name,
            'place_id' => $this->place_id,
            'place_number' => $this->place?->number ?? ($this->data['place_number'] ?? null),
            'subject_user_id' => $this->subject_user_id,
            'subject_name' => $this->subject?->name,
            'actor_id' => $this->actor_id,
            'actor_name' => $this->actor?->name,
            'data' => $this->data ?? [],
        ];
    }
}
