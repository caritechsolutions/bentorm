<?php

namespace App\Filament\Resources\PsvAlerts\Pages;

use App\Filament\Resources\PsvAlerts\PsvAlertResource;
use Filament\Resources\Pages\ManageRecords;

class ManagePsvAlerts extends ManageRecords
{
    protected static string $resource = PsvAlertResource::class;

    protected ?string $subheading = 'Vans that went over the speed limit or left their route. The limits are under Settings → App features → Van tracking.';
}
