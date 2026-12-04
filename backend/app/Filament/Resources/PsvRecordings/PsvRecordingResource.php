<?php

namespace App\Filament\Resources\PsvRecordings;

use App\Filament\Resources\PsvRecordings\Pages\ManagePsvRecordings;
use App\Filament\Resources\PsvRoutes\PsvRouteResource;
use App\Models\PsvRecording;
use App\Models\PsvRoute;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** Drives recorded with the driver app's route learner. "Make a route" turns one into a draft route to check and publish. */
class PsvRecordingResource extends Resource
{
    protected static ?string $model = PsvRecording::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static string|UnitEnum|null $navigationGroup = 'PSV';

    protected static ?string $navigationLabel = 'Recorded drives';

    protected static ?string $modelLabel = 'recorded drive';

    protected static ?int $navigationSort = 2;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user')->withCount('routes'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('label')->label('Drive')->state(fn (PsvRecording $r) => $r->label())->weight('medium')
                    ->description(fn (PsvRecording $r) => collect([PsvRoute::OPERATORS[$r->operator] ?? null, $r->direction])->filter()->implode(' · ')),
                TextColumn::make('user.name')->label('Recorded by'),
                TextColumn::make('started_at')->label('Started')->dateTime('j M Y, g:i a', 'America/Barbados'),
                TextColumn::make('distance_m')->label('Distance')->formatStateUsing(fn ($state) => number_format($state / 1000, 1).' km'),
                TextColumn::make('stops')->label('Stops marked')->state(fn (PsvRecording $r) => count($r->stops ?? [])),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => ['recording' => 'Recording now', 'finished' => 'Finished', 'discarded' => 'Discarded'][$state] ?? $state)
                    ->color(fn ($state) => ['recording' => 'warning', 'finished' => 'success', 'discarded' => 'gray'][$state] ?? 'gray'),
                TextColumn::make('routes_count')->label('Routes made'),
            ])
            ->filters([SelectFilter::make('status')->options(['recording' => 'Recording now', 'finished' => 'Finished', 'discarded' => 'Discarded'])])
            ->recordActions([
                Action::make('makeRoute')->label('Make a route')->icon(Heroicon::OutlinedMap)->color('primary')
                    ->visible(fn (PsvRecording $record) => $record->status === 'finished')
                    ->schema([
                        Select::make('operator')->label('Type')->options(PsvRoute::OPERATORS)->required()->default(fn (PsvRecording $record) => $record->operator ?: 'zr'),
                        TextInput::make('number')->label('Route number')->required()->maxLength(16)->default(fn (PsvRecording $record) => $record->number),
                        TextInput::make('name')->required()->maxLength(160)->placeholder('Bridgetown – Oistins')->default(fn (PsvRecording $record) => $record->name),
                        TextInput::make('direction')->maxLength(80)->placeholder('To Oistins')->default(fn (PsvRecording $record) => $record->direction),
                        TextInput::make('fare')->numeric()->minValue(0)->required()->default(0)->prefix('BBD'),
                    ])
                    ->modalDescription('Creates a draft route from this drive. You then check the line and stops on the map and publish it.')
                    ->action(function (PsvRecording $record, array $data) {
                        if (count($record->cleanPath()) < 2) {
                            Notification::make()->title('This drive is too short to make a route')->danger()->send();

                            return null;
                        }
                        $route = $record->toRoute([
                            'operator' => $data['operator'], 'number' => $data['number'], 'name' => $data['name'], 'direction' => $data['direction'] ?? null,
                            'fare' => $data['fare'], 'hail_anywhere' => $data['operator'] !== 'transport_board',
                        ]);
                        Notification::make()->title('Draft route created')->success()->send();

                        return redirect(PsvRouteResource::getUrl('edit', ['record' => $route]));
                    }),
                DeleteAction::make()->visible(fn (PsvRecording $record) => $record->routes_count === 0 && $record->status !== 'recording'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePsvRecordings::route('/')];
    }
}
