<?php

namespace App\Filament\Fleet\Resources\VanAlerts;

use App\Filament\Fleet\Resources\VanAlerts\Pages\ManageVanAlerts;
use App\Models\PsvAlert;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** Speeding and off-route alerts for the fleet's vans. Read only. */
class VanAlertResource extends Resource
{
    protected static ?string $model = PsvAlert::class;

    protected static ?string $tenantOwnershipRelationshipName = 'fleet';

    protected static ?string $tenantRelationshipName = 'vanAlerts';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static ?string $navigationLabel = 'Van alerts';

    protected static ?string $modelLabel = 'alert';

    protected static ?string $slug = 'van-alerts';

    protected static ?int $navigationSort = 5;

    public static function table(Table $table): Table
    {
        return self::columns($table->modifyQueryUsing(fn ($query) => $query->with(['van', 'driver'])));
    }

    /** Shared with the admin panel's list. */
    public static function columns(Table $table, array $extra = []): Table
    {
        return $table->defaultSort('started_at', 'desc')
            ->columns([
                TextColumn::make('started_at')->label('When')->dateTime('D j M, g:i a')->timezone('America/Barbados')->sortable(),
                TextColumn::make('van.plate')->label('Van')->weight('bold')->description(fn (PsvAlert $r) => $r->van?->line())->searchable(),
                TextColumn::make('driver.name')->label('Driver')->placeholder('—')->searchable(),
                TextColumn::make('type')->badge()->formatStateUsing(fn ($state) => $state === PsvAlert::SPEEDING ? 'Speeding' : 'Off route')
                    ->color(fn ($state) => $state === PsvAlert::SPEEDING ? 'danger' : 'warning'),
                TextColumn::make('peak')->label('What')->formatStateUsing(fn ($s, PsvAlert $r) => $r->summary()),
                TextColumn::make('ended_at')->label('Lasted')->placeholder('Still going')
                    ->formatStateUsing(function ($s, PsvAlert $r) {
                        $secs = (int) $r->started_at->diffInSeconds($r->ended_at, true);

                        return $secs < 90 ? "{$secs} s" : round($secs / 60).' min';
                    }),
                TextColumn::make('lat')->label('Where')->formatStateUsing(fn ($s, PsvAlert $r) => $r->lat ? 'Map' : null)->placeholder('—')
                    ->url(fn (PsvAlert $r) => $r->lat ? "https://www.google.com/maps?q={$r->lat},{$r->lng}" : null, true),
                ...$extra,
            ])
            ->filters([SelectFilter::make('type')->options([PsvAlert::SPEEDING => 'Speeding', PsvAlert::OFF_ROUTE => 'Off route'])]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => ManageVanAlerts::route('/')];
    }
}
