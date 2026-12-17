<?php

namespace App\Filament\Resources\PsvVanRatings;

use App\Filament\Fleet\Resources\VanRatings\VanRatingResource;
use App\Filament\Resources\PsvVanRatings\Pages\ManagePsvVanRatings;
use App\Models\PsvVanRating;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** Riders' ratings of vans, across every fleet. Read only. */
class PsvVanRatingResource extends Resource
{
    protected static ?string $model = PsvVanRating::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static string|UnitEnum|null $navigationGroup = 'PSV';

    protected static ?string $navigationLabel = 'Van ratings';

    protected static ?string $modelLabel = 'van rating';

    protected static ?string $slug = 'psv-van-ratings';

    protected static ?int $navigationSort = 6;

    public static function table(Table $table): Table
    {
        return VanRatingResource::columns($table->modifyQueryUsing(fn ($query) => $query->with(['van.fleet', 'driver', 'rater'])), [
            TextColumn::make('van.fleet.name')->label('Fleet'),
            TextColumn::make('rater.name')->label('Rider')->description(fn (PsvVanRating $r) => $r->rater?->phone),
        ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => ManagePsvVanRatings::route('/')];
    }
}
