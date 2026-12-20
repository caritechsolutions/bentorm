<?php

namespace App\Filament\Resources\PsvDuties\Pages;

use App\Filament\Resources\PsvDuties\PsvDutyResource;
use Filament\Resources\Pages\ManageRecords;

class ManagePsvDuties extends ManageRecords
{
    protected static string $resource = PsvDutyResource::class;

    protected ?string $subheading = 'Each time a van went on duty. "View on map" shows where it went; trails are kept for the days set under Settings → App features → Van tracking.';
}
