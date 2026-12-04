<?php

namespace App\Filament\Resources\PsvRoutes\Pages;

use App\Filament\Resources\PsvRoutes\PsvRouteResource;
use Filament\Resources\Pages\CreateRecord;

class CreatePsvRoute extends CreateRecord
{
    protected static string $resource = PsvRouteResource::class;

    private array $stops = [];

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $map = is_array($data['map'] ?? null) ? $data['map'] : [];
        $this->stops = is_array($map['stops'] ?? null) ? $map['stops'] : [];
        $data['path'] = is_array($map['path'] ?? null) ? $map['path'] : [];
        $data['status'] = 'draft';
        unset($data['map']);

        return $data;
    }

    protected function afterCreate(): void
    {
        PsvRouteResource::saveStops($this->record, $this->stops);
    }

    protected function getRedirectUrl(): string
    {
        return PsvRouteResource::getUrl('edit', ['record' => $this->record]);
    }
}
