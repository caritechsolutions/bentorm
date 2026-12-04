<?php

namespace App\Filament\Resources\PsvMappers;

use App\Filament\Resources\PsvMappers\Pages\ManagePsvMappers;
use App\Models\PsvMapper;
use App\Models\User;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** Who sees "Route learner" in the driver app. They sign in to the driver app with their usual number. */
class PsvMapperResource extends Resource
{
    protected static ?string $model = PsvMapper::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'PSV';

    protected static ?string $navigationLabel = 'Route mappers';

    protected static ?string $modelLabel = 'route mapper';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Select::make('user_id')->label('Person')->required()->unique(ignoreRecord: true)
                ->searchable()
                ->getSearchResultsUsing(fn (string $search) => User::query()->where('role', 'driver')
                    ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))
                    ->limit(20)->get()->mapWithKeys(fn (User $u) => [$u->id => "{$u->name} ({$u->phone})"])->all())
                ->getOptionLabelUsing(fn ($value) => ($u = User::query()->find($value)) ? "{$u->name} ({$u->phone})" : null)
                ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                    if (! User::query()->whereKey($value)->where('role', 'driver')->exists()) {
                        $fail('Choose someone with a driver account: the route learner is in the driver app.');
                    }
                })
                ->helperText('Search drivers by name or phone number. The route learner is in the driver app, so the person needs a driver account (they don\'t need to be approved to take rides).'),
            TextInput::make('note')->maxLength(160)->placeholder('e.g. mapping the south coast routes'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('user.name')->label('Person')->weight('medium')->description(fn (PsvMapper $r) => $r->user?->phone),
                TextColumn::make('note')->placeholder('—'),
                TextColumn::make('created_at')->label('Added')->date(),
            ])
            ->recordActions([DeleteAction::make()->label('Remove')]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePsvMappers::route('/')];
    }
}
