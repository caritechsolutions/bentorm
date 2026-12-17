<?php

namespace App\Filament\Resources\PsvVans;

use App\Filament\Resources\PsvVans\Pages\ManagePsvVans;
use App\Models\PsvVan;
use App\Services\Psv\PsvVanService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Vans (ZRs, minibuses) that fleets have added. A van shows to riders only after it is approved here and a driver
 * of the fleet goes on duty in it. Owners add and change vans in the fleet portal.
 */
class PsvVanResource extends Resource
{
    protected static ?string $model = PsvVan::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static string|UnitEnum|null $navigationGroup = 'PSV';

    protected static ?string $navigationLabel = 'Vans';

    protected static ?string $modelLabel = 'van';

    protected static ?string $slug = 'psv-vans';

    protected static ?int $navigationSort = 4;

    public static function getNavigationBadge(): ?string
    {
        return ($n = PsvVan::query()->where('status', PsvVan::PENDING)->count()) ? (string) $n : null;
    }

    public static function table(Table $table): Table
    {
        $set = function (PsvVan $van, string $status, ?string $note = null): void {
            $van->forceFill(['status' => $status, 'status_note' => $note, 'approved_at' => $status === PsvVan::APPROVED ? now() : $van->approved_at])->save();
            if ($status !== PsvVan::APPROVED && ($duty = $van->duty()->first())) {
                app(PsvVanService::class)->end($duty, 'admin');
            }
            Notification::make()->title('Saved')->success()->send();
        };
        $why = [TextInput::make('note')->label('Reason (the owner sees this)')->required()->maxLength(255)];

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['fleet', 'duty.driver']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('plate')->weight('bold')->searchable()->description(fn (PsvVan $r) => $r->label),
                TextColumn::make('fleet.name')->label('Fleet')->searchable(),
                TextColumn::make('number')->label('Route')->formatStateUsing(fn ($s, PsvVan $r) => $r->line())
                    ->description(fn (PsvVan $r) => $r->routes()->first()?->name ?? 'No published route with this number')->searchable(),
                TextColumn::make('status')->badge()->color(fn ($state) => match ($state) { 'approved' => 'success', 'pending' => 'warning', default => 'danger' })
                    ->formatStateUsing(fn ($state) => ucfirst($state))->description(fn (PsvVan $r) => $r->status_note),
                TextColumn::make('rating_avg')->label('Rating')
                    ->formatStateUsing(fn ($s, PsvVan $r) => $r->rating_count ? number_format((float) $r->rating_avg, 1).' ★ ('.$r->rating_count.')' : '—')->placeholder('—'),
                TextColumn::make('id')->label('On the road')->formatStateUsing(fn ($s, PsvVan $r) => $r->duty?->driver?->name ?? '—'),
            ])
            ->filters([
                SelectFilter::make('status')->options(['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'suspended' => 'Suspended']),
                SelectFilter::make('operator')->label('Kind')->options(PsvVan::OPERATORS),
            ])
            ->recordActions([
                Action::make('approve')->icon(Heroicon::OutlinedCheckCircle)->color('success')->requiresConfirmation()
                    ->modalDescription('The fleet\'s drivers can go on duty in this van and riders will see it on its route.')
                    ->visible(fn (PsvVan $r) => $r->status !== PsvVan::APPROVED)
                    ->action(fn (PsvVan $r) => $set($r, PsvVan::APPROVED)),
                Action::make('reject')->icon(Heroicon::OutlinedXCircle)->color('danger')->schema($why)
                    ->visible(fn (PsvVan $r) => $r->status === PsvVan::PENDING)
                    ->action(fn (PsvVan $r, array $data) => $set($r, PsvVan::REJECTED, $data['note'])),
                Action::make('suspend')->icon(Heroicon::OutlinedNoSymbol)->color('danger')->schema($why)
                    ->modalDescription('The van is taken off the road now and can\'t go on duty until it is approved again.')
                    ->visible(fn (PsvVan $r) => $r->status === PsvVan::APPROVED)
                    ->action(fn (PsvVan $r, array $data) => $set($r, PsvVan::SUSPENDED, $data['note'])),
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => ManagePsvVans::route('/')];
    }
}
