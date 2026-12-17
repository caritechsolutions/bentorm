<?php

namespace App\Filament\Fleet\Resources\VanRatings\Pages;

use App\Filament\Fleet\Resources\VanRatings\VanRatingResource;
use Filament\Resources\Pages\ManageRecords;

class ManageVanRatings extends ManageRecords
{
    protected static string $resource = VanRatingResource::class;

    protected ?string $subheading = 'Ratings riders gave your vans while they were at or in the van.';
}
