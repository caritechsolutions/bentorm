<?php

namespace App\Filament\Fleet\Resources\VanAlerts\Pages;

use App\Filament\Fleet\Resources\VanAlerts\VanAlertResource;
use Filament\Resources\Pages\ManageRecords;

class ManageVanAlerts extends ManageRecords
{
    protected static string $resource = VanAlertResource::class;

    protected ?string $subheading = 'When one of your vans goes over the speed limit or leaves its route.';
}
