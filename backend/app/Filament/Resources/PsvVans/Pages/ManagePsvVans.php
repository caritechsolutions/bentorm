<?php

namespace App\Filament\Resources\PsvVans\Pages;

use App\Filament\Resources\PsvVans\PsvVanResource;
use Filament\Resources\Pages\ManageRecords;

class ManagePsvVans extends ManageRecords
{
    protected static string $resource = PsvVanResource::class;

    protected ?string $subheading = 'Fleet owners add vans in the fleet portal. Approve a van here before it can go on the road. Limits are under Settings → App features → Van tracking.';
}
