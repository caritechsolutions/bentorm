<?php

namespace App\Filament\Resources\PsvRoutes;

use App\Filament\Resources\PsvRoutes\Pages\CreatePsvRoute;
use App\Filament\Resources\PsvRoutes\Pages\EditPsvRoute;
use App\Filament\Resources\PsvRoutes\Pages\ListPsvRoutes;
use App\Models\PsvRoute;
use App\Models\ServiceArea;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use App\Services\Psv\PsvRouteDrafter;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * PSV routes (Transport Board buses, minibuses, ZRs). One route = one direction of travel; the way back is its own
 * route ("Make the return route"). Riders only see published routes, and only while PSV is on in App features.
 */
class PsvRouteResource extends Resource
{
    protected static ?string $model = PsvRoute::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;

    protected static string|UnitEnum|null $navigationGroup = 'PSV';

    protected static ?string $navigationLabel = 'Routes';

    protected static ?string $modelLabel = 'route';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Route')->columns(3)->columnSpanFull()->schema([
                Select::make('operator')->label('Type')->options(PsvRoute::OPERATORS)->required()->default('zr'),
                TextInput::make('number')->label('Route number')->required()->maxLength(16)->placeholder('11'),
                TextInput::make('name')->required()->maxLength(160)->placeholder('Bridgetown – Oistins'),
                TextInput::make('direction')->maxLength(80)->placeholder('To Oistins')->helperText('Which way this route travels. The way back is a separate route.'),
                TextInput::make('fare')->numeric()->minValue(0)->required()->default(0)->prefix('BBD'),
                Select::make('service_area_id')->label('Area')->placeholder('—')
                    ->options(fn () => ServiceArea::query()->where('type', 'service')->pluck('name', 'id')),
                Toggle::make('hail_anywhere')->label('Can be flagged down anywhere along the route')->default(true)
                    ->helperText('Off = riders board and get off at the stops only (Transport Board buses).')->columnSpanFull(),
            ]),
            Section::make('Timing')->columns(4)->columnSpanFull()->collapsible()
                ->description('Optional. Without these, riders are told to expect a set wait and the average speed from App features.')->schema([
                    TimePicker::make('first_departure')->label('First departure')->seconds(false),
                    TimePicker::make('last_departure')->label('Last departure')->seconds(false),
                    TextInput::make('headway_minutes')->label('About one every')->numeric()->minValue(1)->maxValue(600)->suffix('min'),
                    TextInput::make('speed_kmh')->label('Average speed')->numeric()->minValue(5)->maxValue(100)->suffix('km/h')
                        ->helperText('Filled in from the drive when the route was recorded.'),
                    Textarea::make('timetable_text')->label('Timetable (from the import): departures from the first stop')->rows(4)->disabled()->dehydrated(false)
                        ->columnSpanFull()
                        ->visible(fn (?PsvRoute $record) => (bool) $record?->hasTimetable()),
                ]),
            Section::make('Line and stops')->columnSpanFull()->schema([
                ViewField::make('map')->hiddenLabel()->view('filament.forms.psv-route-map'),
            ]),
            Section::make('Route as written')->columnSpanFull()->collapsible()
                ->description('The official description, e.g. from the Transport Authority: "A to B via road, road, …, return via …". Not shown to riders. "Draw line from the description" (top of this page, after saving) drafts the line from it.')
                ->schema([
                    Textarea::make('source_description')->hiddenLabel()->rows(4)->maxLength(4000),
                    Textarea::make('source_notes')->label('To check (from the import)')->rows(2)->disabled()->dehydrated(false)
                        ->visible(fn (?PsvRoute $record) => filled($record?->source_notes)),
                ]),
            Section::make('Notes')->columnSpanFull()->collapsed()->schema([
                ColorPicker::make('color')->label('Colour on the map')->helperText('Leave empty for the usual colour of this type of vehicle.'),
                Textarea::make('notes')->rows(3)->maxLength(2000)->helperText('Shown to riders on the route page, e.g. "Does not run on Sundays".'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('number')
            ->columns([
                TextColumn::make('operator')->label('Type')->badge()->formatStateUsing(fn ($state) => PsvRoute::OPERATORS[$state] ?? $state)
                    ->color(fn ($state) => ['transport_board' => 'info', 'minibus' => 'warning', 'zr' => 'gray'][$state] ?? 'gray'),
                TextColumn::make('number')->weight('bold')->searchable()->sortable(),
                TextColumn::make('name')->searchable()->description(fn (PsvRoute $r) => $r->direction),
                TextColumn::make('length_m')->label('Length')->formatStateUsing(fn ($state) => number_format($state / 1000, 1).' km'),
                TextColumn::make('stops_count')->counts('stops')->label('Stops'),
                TextColumn::make('fare')->money(fn (PsvRoute $r) => $r->currency),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => ucfirst($state))->color(fn ($state) => $state === 'published' ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('operator')->label('Type')->options(PsvRoute::OPERATORS),
                SelectFilter::make('status')->options(['draft' => 'Draft', 'published' => 'Published']),
                Filter::make('flagged')->label('Import left a note to check')->query(fn ($query) => $query->whereNotNull('source_notes')),
                Filter::make('no_line')->label('No line yet')->query(fn ($query) => $query->where('length_m', '<', 200)),
            ])
            ->recordActions([EditAction::make(), ...self::routeActions(), DeleteAction::make()]);
    }

    /** Publish / unpublish / make the return route — used on the list and on the edit page. @return Action[] */
    public static function routeActions(): array
    {
        return [
            Action::make('publish')->label('Publish')->icon(Heroicon::OutlinedCheckBadge)->color('success')
                ->visible(fn (PsvRoute $record) => ! $record->isPublished())
                ->requiresConfirmation()->modalDescription('Riders will be offered this route in journey suggestions.')
                ->action(function (PsvRoute $record): void {
                    if ($problems = $record->publishProblems()) {
                        Notification::make()->title('Not ready to publish')->body(implode(' ', $problems))->danger()->send();

                        return;
                    }
                    $record->update(['status' => 'published']);
                    Notification::make()->title($record->label().' published')->success()->send();
                }),
            Action::make('unpublish')->label('Unpublish')->icon(Heroicon::OutlinedEyeSlash)->color('gray')
                ->visible(fn (PsvRoute $record) => $record->isPublished())
                ->requiresConfirmation()->modalDescription('Riders will no longer be offered this route. Nothing is deleted.')
                ->action(function (PsvRoute $record): void {
                    $record->update(['status' => 'draft']);
                    Notification::make()->title($record->label().' is a draft again')->success()->send();
                }),
            Action::make('draftLine')->label('Draw line from the description')->icon(Heroicon::OutlinedMapPin)->color('gray')
                ->visible(fn () => PsvRouteDrafter::configured())
                ->schema([
                    Textarea::make('description')->label('Route as written')->rows(6)->required()->maxLength(4000)
                        ->default(fn (PsvRoute $record) => $record->source_description)
                        ->helperText('Places in the order the vehicle passes them, separated by commas. "A to B via …" and "return via same route to …" are understood.'),
                    Radio::make('direction')->label('Which way does this route travel?')->required()->default('outbound')
                        ->options(['outbound' => 'The way out (the first part of the description)', 'return' => 'The way back (after "return via …")']),
                ])
                ->modalDescription('Looks up each place on Google Maps and drafts the line along the roads between them. It replaces the line this route has now. Check the result on the map: a name can match the wrong place, and the road chosen is not always the one the vehicle takes.')
                ->modalSubmitActionLabel('Draw the line')
                ->action(function (PsvRoute $record, array $data) {
                    $names = PsvRouteDrafter::parse($data['description'])[$data['direction']] ?? [];
                    if (count($names) < 2) {
                        Notification::make()->title('Could not read the description')
                            ->body($data['direction'] === 'return' ? 'No way back was found in the text. Add "return via …", or choose the way out.' : 'List at least two places, separated by commas.')
                            ->danger()->send();

                        return null;
                    }
                    try {
                        $draft = app(PsvRouteDrafter::class)->draft($names);
                    } catch (\Throwable $e) {
                        report($e);
                        Notification::make()->title('Google Maps could not be reached')->body('Nothing was changed. Please try again.')->danger()->send();

                        return null;
                    }
                    $missing = array_column(array_filter($draft['places'], fn ($p) => ! $p['found']), 'name');
                    if ($draft['error'] || count($draft['path']) < 2) {
                        Notification::make()->title('No line could be drawn')
                            ->body(($draft['error'] ?? 'No route was found.').($missing ? ' Not found: '.implode(', ', $missing).'.' : ''))->danger()->persistent()->send();

                        return null;
                    }
                    // An unchecked line must not reach riders: a published route goes back to draft until it is reviewed.
                    $wasPublished = $record->isPublished();
                    $record->update(['path' => $draft['path'], 'source_description' => $data['description'], 'status' => 'draft']);
                    $found = count($draft['places']) - count($missing);
                    Notification::make()->title('Line drafted — please check it on the map')
                        ->body("Followed {$found} of ".count($draft['places']).' places, '.number_format($record->fresh()->length_m / 1000, 1).' km.'
                            .($missing ? ' Not found, so not used: '.implode(', ', $missing).'.' : '')
                            .($wasPublished ? ' The route is a draft again until you publish it.' : ''))
                        ->success()->persistent()->send();

                    return redirect(self::getUrl('edit', ['record' => $record]));
                }),
            Action::make('returnRoute')->label('Make the return route')->icon(Heroicon::OutlinedArrowsRightLeft)->color('gray')
                ->schema([
                    TextInput::make('name')->required()->maxLength(160)->default(fn (PsvRoute $record) => self::reversedName($record->name)),
                    TextInput::make('direction')->maxLength(80)->placeholder('To Bridgetown'),
                ])
                ->modalDescription('Creates a draft with the same line and stops, travelling the other way. Check it on the map: one-way streets often differ.')
                ->action(function (PsvRoute $record, array $data) {
                    $copy = self::makeReturn($record, $data['name'], $data['direction'] ?? null);
                    Notification::make()->title('Return route created as a draft')->success()->send();

                    return redirect(self::getUrl('edit', ['record' => $copy]));
                }),
        ];
    }

    public static function makeReturn(PsvRoute $route, string $name, ?string $direction): PsvRoute
    {
        $copy = PsvRoute::query()->create([
            'service_area_id' => $route->service_area_id, 'operator' => $route->operator, 'number' => $route->number, 'name' => $name,
            'direction' => $direction, 'fare' => $route->fare, 'currency' => $route->currency, 'color' => $route->color,
            'hail_anywhere' => $route->hail_anywhere, 'path' => array_reverse($route->path ?? []), 'first_departure' => $route->first_departure,
            'last_departure' => $route->last_departure, 'headway_minutes' => $route->headway_minutes, 'speed_kmh' => $route->speed_kmh, 'status' => 'draft',
        ]);
        foreach ($route->stops as $s) {
            $copy->stops()->create(['name' => $s->name, 'lat' => $s->lat, 'lng' => $s->lng]);
        }
        $copy->placeStops();

        return $copy;
    }

    /** "Bridgetown – Oistins" → "Oistins – Bridgetown" */
    public static function reversedName(string $name): string
    {
        foreach ([' – ', ' - ', ' to '] as $sep) {
            if (str_contains($name, $sep)) {
                return implode($sep, array_reverse(explode($sep, $name)));
            }
        }

        return $name.' (return)';
    }

    /** Form state for the map from a route. */
    public static function mapState(?PsvRoute $route): array
    {
        return [
            'path' => $route?->path ?? [],
            'stops' => $route ? $route->stops->map(fn ($s) => ['name' => $s->name, 'lat' => $s->lat, 'lng' => $s->lng])->all() : [],
            'raw' => $route?->recording ? \App\Support\PsvGeometry::simplify(\App\Support\PsvGeometry::clean($route->recording->points ?? []), 3.0) : null,
        ];
    }

    /** Writes the stops drawn on the map (replacing the old ones) and puts them in travel order. */
    public static function saveStops(PsvRoute $route, array $stops): void
    {
        // A stop that hasn't moved keeps its scheduled time (imported bus routes).
        $timed = $route->stops()->whereNotNull('time_s')->get()->all();
        $route->stops()->delete();
        $n = 0;
        foreach ($stops as $s) {
            if (! is_array($s) || ! isset($s['lat'], $s['lng']) || ! is_numeric($s['lat']) || ! is_numeric($s['lng'])) {
                continue;
            }
            $n++;
            $time = null;
            foreach ($timed as $k => $old) {
                if (\App\Support\PsvGeometry::dist((float) $s['lat'], (float) $s['lng'], $old->lat, $old->lng) <= 15) {
                    $time = $old->time_s;
                    unset($timed[$k]);
                    break;
                }
            }
            $route->stops()->create(['name' => mb_substr(trim((string) ($s['name'] ?? '')), 0, 120) ?: 'Stop '.$n, 'lat' => (float) $s['lat'], 'lng' => (float) $s['lng'], 'time_s' => $time]);
        }
        $route->placeStops();
        \App\Services\Psv\PsvIndex::forget();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPsvRoutes::route('/'),
            'create' => CreatePsvRoute::route('/create'),
            'edit' => EditPsvRoute::route('/{record}/edit'),
        ];
    }
}
