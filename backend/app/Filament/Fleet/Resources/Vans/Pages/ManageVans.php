<?php

namespace App\Filament\Fleet\Resources\Vans\Pages;

use App\Filament\Fleet\Resources\Vans\VanResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageVans extends ManageRecords
{
    protected static string $resource = VanResource::class;

    protected ?string $subheading = 'Add each van and the route it runs. Ride Coop checks the van, then your drivers can go on duty in it from the Ride Coop Driver app (give them the van under Drivers).';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Add a van')];
    }
}
