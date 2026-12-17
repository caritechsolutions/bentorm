<?php

namespace App\Filament\Resources\PsvAlerts;

use App\Filament\Fleet\Resources\VanAlerts\VanAlertResource;
use App\Filament\Resources\PsvAlerts\Pages\ManagePsvAlerts;
use App\Models\PsvAlert;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** Speeding and off-route alerts from every fleet's vans. Read only. */
class PsvAlertResource extends Resource
{
    protected static ?string $model = PsvAlert::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static string|UnitEnum|null $navigationGroup = 'PSV';

    protected static ?string $navigationLabel = 'Van alerts';

    protected static ?string $modelLabel = 'van alert';

    protected static ?string $slug = 'psv-alerts';

    protected static ?int $navigationSort = 5;

    public static function table(Table $table): Table
    {
        return VanAlertResource::columns($table->modifyQueryUsing(fn ($query) => $query->with(['van', 'driver', 'fleet'])),
            [TextColumn::make('fleet.name')->label('Fleet')->searchable()]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => ManagePsvAlerts::route('/')];
    }
}
