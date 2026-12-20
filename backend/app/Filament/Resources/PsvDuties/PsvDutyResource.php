<?php

namespace App\Filament\Resources\PsvDuties;

use App\Filament\Resources\PsvDuties\Pages\ManagePsvDuties;
use App\Models\PsvDuty;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Every time a van went on duty: who drove, when, how far, and where it went on a map. Admins only — fleet owners
 * see the stretches that raised an alert, not the whole day. Read only.
 */
class PsvDutyResource extends Resource
{
    protected static ?string $model = PsvDuty::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|UnitEnum|null $navigationGroup = 'PSV';

    protected static ?string $navigationLabel = 'Van duties';

    protected static ?string $modelLabel = 'van duty';

    protected static ?string $pluralModelLabel = 'van duties';

    protected static ?string $slug = 'psv-duties';

    protected static ?int $navigationSort = 7;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['van.fleet', 'driver'])->withCount('alerts'))
            ->defaultSort('started_at', 'desc')
            ->columns([
                TextColumn::make('started_at')->label('On duty')->dateTime('D j M, g:i a')->timezone('America/Barbados')->sortable()
                    ->description(fn (PsvDuty $r) => $r->ended_at ? 'until '.$r->ended_at->timezone('America/Barbados')->format('g:i a').match ($r->ended_reason) {
                        'quiet' => ' (phone went quiet)', 'owner' => ' (van taken back)', 'admin' => ' (taken off the road)', default => '',
                    } : 'On the road now'),
                TextColumn::make('van.plate')->label('Van')->weight('bold')->description(fn (PsvDuty $r) => $r->van?->line())->searchable(),
                TextColumn::make('driver.name')->label('Driver')->searchable(),
                TextColumn::make('van.fleet.name')->label('Fleet')->searchable(),
                TextColumn::make('distance_m')->label('Distance')->formatStateUsing(fn ($state) => number_format($state / 1000, 1).' km'),
                TextColumn::make('max_speed_kmh')->label('Top speed')->formatStateUsing(fn ($state) => round((float) $state).' km/h'),
                TextColumn::make('alerts_count')->label('Alerts')->badge()->color(fn ($state) => $state ? 'danger' : 'gray'),
                TextColumn::make('id')->label('Where')->formatStateUsing(fn () => 'View on map')->color('primary')
                    ->url(fn (PsvDuty $r) => route('psv.duty.map', ['duty' => $r->public_id], false), true),
            ])
            ->filters([Filter::make('running')->label('On the road now')->query(fn ($query) => $query->whereNull('ended_at'))]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => ManagePsvDuties::route('/')];
    }
}
