<?php

namespace App\Filament\Resources\PsvMappers\Pages;

use App\Filament\Resources\PsvMappers\PsvMapperResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePsvMappers extends ManageRecords
{
    protected static string $resource = PsvMapperResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Add a route mapper')];
    }
}
