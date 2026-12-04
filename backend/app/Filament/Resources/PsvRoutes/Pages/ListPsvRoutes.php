<?php

namespace App\Filament\Resources\PsvRoutes\Pages;

use App\Filament\Resources\PsvRoutes\PsvRouteResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPsvRoutes extends ListRecords
{
    protected static string $resource = PsvRouteResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Draw a route')];
    }
}
