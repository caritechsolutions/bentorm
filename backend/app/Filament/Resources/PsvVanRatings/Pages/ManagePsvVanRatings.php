<?php

namespace App\Filament\Resources\PsvVanRatings\Pages;

use App\Filament\Resources\PsvVanRatings\PsvVanRatingResource;
use Filament\Resources\Pages\ManageRecords;

class ManagePsvVanRatings extends ManageRecords
{
    protected static string $resource = PsvVanRatingResource::class;

    protected ?string $subheading = 'What riders said about vans. A rider must be at or in the van to rate it, once a day per van.';
}
