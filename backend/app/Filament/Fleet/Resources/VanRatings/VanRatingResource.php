<?php

namespace App\Filament\Fleet\Resources\VanRatings;

use App\Filament\Fleet\Resources\VanRatings\Pages\ManageVanRatings;
use App\Models\PsvVanRating;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** What riders said about the fleet's vans. Read only; riders are not named. */
class VanRatingResource extends Resource
{
    protected static ?string $model = PsvVanRating::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static ?string $navigationLabel = 'Van ratings';

    protected static ?string $modelLabel = 'rating';

    protected static ?string $slug = 'van-ratings';

    protected static ?int $navigationSort = 6;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereHas('van', fn ($q) => $q->where('fleet_id', Filament::getTenant()?->getKey()))->with(['van', 'driver']);
    }

    public static function table(Table $table): Table
    {
        return self::columns($table);
    }

    /** Shared with the admin panel's list. */
    public static function columns(Table $table, array $extra = []): Table
    {
        return $table->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('D j M, g:i a')->timezone('America/Barbados')->sortable(),
                TextColumn::make('van.plate')->label('Van')->weight('bold')->description(fn (PsvVanRating $r) => $r->van?->line())->searchable(),
                TextColumn::make('driver.name')->label('Driver')->placeholder('—')->searchable(),
                TextColumn::make('score')->label('Rating')->formatStateUsing(fn ($state) => str_repeat('★', (int) $state).str_repeat('☆', 5 - (int) $state))
                    ->color(fn ($state) => $state >= 4 ? 'success' : ($state <= 2 ? 'danger' : 'warning'))->sortable(),
                TextColumn::make('comment')->placeholder('—')->wrap(),
                ...$extra,
            ])
            ->filters([SelectFilter::make('score')->options([5 => '5 stars', 4 => '4 stars', 3 => '3 stars', 2 => '2 stars', 1 => '1 star'])]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => ManageVanRatings::route('/')];
    }
}
