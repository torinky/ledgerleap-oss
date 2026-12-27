<?php

namespace App\Http\Resources;

use App\Http\Resources\Api\V1\LedgerDefineResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LedgerResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'content' => $this->content,
            'define' => new LedgerDefineResource($this->whenLoaded('define')),
            // 必要に応じて他のリレーションや属性を追加
        ];
    }
}
