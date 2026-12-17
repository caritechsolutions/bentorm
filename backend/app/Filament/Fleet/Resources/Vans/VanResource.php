<?php

namespace App\Filament\Fleet\Resources\Vans;

use App\Filament\Fleet\Resources\Vans\Pages\ManageVans;
use App\Models\PsvRoute;
use App\Models\PsvVan;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The fleet's vans (ZRs and minibuses). Each van runs one route, chosen here. Ride Coop checks a van before it can
 * go on the road; changing an approved van sends it back for a check. Who drives which van is set on Drivers.
 */
class VanResource extends Resource
{
    protected static ?string $model = PsvVan::class;

    protected static ?string $tenantRelationshipName = 'vans';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static ?string $navigationLabel = 'Vans';

    protected static ?string $modelLabel = 'van';

    protected static ?string $slug = 'vans';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'plate';

    /** Route numbers that are on Ride Coop for a kind of van: number => "11 · Bridgetown – Oistins". */
    public static function routeOptions(?string $operator): array
    {
        if (! $operator) {
            return [];
        }

        return PsvRoute::query()->published()->where('operator', $operator)->orderByRaw('LENGTH(number), number')->orderBy('id')->get()
            ->unique('number')->mapWithKeys(fn (PsvRoute $r) => [$r->number => "{$r->number} · {$r->name}"])->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('plate')->label('Number plate')->required()->maxLength(16)
                ->dehydrateStateUsing(fn ($state) => PsvVan::cleanPlate($state))
                ->rule(fn (?PsvVan $record) => function (string $attr, $value, $fail) use ($record) {
                    if (PsvVan::query()->where('plate', PsvVan::cleanPlate($value))->when($record, fn ($q) => $q->whereKeyNot($record->id))->exists()) {
                        $fail('This plate is already registered with Ride Coop. If it is your van, ask Ride Coop to move it into your fleet.');
                    }
                }),
            Select::make('operator')->label('Kind of van')->options(PsvVan::OPERATORS)->required()->live()
                ->afterStateUpdated(fn (Set $set) => $set('number', null)),
            Select::make('number')->label('Route')->required()->searchable()->columnSpanFull()
                ->options(fn (Get $get) => self::routeOptions($get('operator')))
                ->helperText('The route this van runs. Riders see the van on this route while a driver is on duty in it.'),
            TextInput::make('label')->label('Name on the van')->maxLength(60)->placeholder('optional'),
            TextInput::make('colour')->maxLength(32),
            TextInput::make('seats')->label('Passenger seats')->numeric()->minValue(1)->maxValue(60),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('duty.driver'))
            ->defaultSort('plate')
            ->columns([
                TextColumn::make('plate')->weight('bold')->searchable()->description(fn (PsvVan $r) => $r->label),
                TextColumn::make('number')->label('Route')->formatStateUsing(fn ($s, PsvVan $r) => $r->line())
                    ->description(fn (PsvVan $r) => self::routeOptions($r->operator)[$r->number] ?? 'This route is not on Ride Coop yet'),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn ($state) => match ($state) { 'pending' => 'Being checked', 'approved' => 'Approved', 'rejected' => 'Not accepted', 'suspended' => 'Suspended', default => $state })
                    ->color(fn ($state) => match ($state) { 'approved' => 'success', 'pending' => 'warning', default => 'danger' })
                    ->description(fn (PsvVan $r) => $r->status_note),
                TextColumn::make('rating_avg')->label('Rating')
                    ->formatStateUsing(fn ($s, PsvVan $r) => $r->rating_count ? number_format((float) $r->rating_avg, 1).' ★ ('.$r->rating_count.')' : '—')->placeholder('—'),
                TextColumn::make('id')->label('On the road')->formatStateUsing(fn ($s, PsvVan $r) => $r->duty?->driver?->name ?? '—'),
            ])
            ->recordActions([
                EditAction::make()->using(fn (PsvVan $record, array $data) => self::save($record, $data)),
                DeleteAction::make()->label('Remove')->modalDescription('The van is taken out of your fleet, with its ratings and alerts.')
                    ->visible(fn (PsvVan $r) => $r->duty === null),
            ]);
    }

    /** Changing an approved van's plate or route sends it back for a check. */
    public static function save(PsvVan $van, array $data): PsvVan
    {
        $van->fill($data);
        if ($van->isDirty(['plate', 'operator', 'number']) && $van->status === PsvVan::APPROVED) {
            abort_if($van->duty()->exists(), 409, 'Someone is on the road in this van. Change it when it is off duty.');
            $van->status = PsvVan::PENDING;
        }
        $van->save();

        return $van;
    }

    public static function getPages(): array
    {
        return ['index' => ManageVans::route('/')];
    }
}
