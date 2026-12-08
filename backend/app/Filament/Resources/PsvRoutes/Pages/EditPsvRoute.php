<?php

namespace App\Filament\Resources\PsvRoutes\Pages;

use App\Filament\Resources\PsvRoutes\PsvRouteResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditPsvRoute extends EditRecord
{
    protected static string $resource = PsvRouteResource::class;

    private array $stops = [];

    protected function getHeaderActions(): array
    {
        return [...PsvRouteResource::routeActions(), DeleteAction::make()];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['map'] = PsvRouteResource::mapState($this->record);
        $data['timetable_text'] = $this->record->timetableText();
        unset($data['timetable']);

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $map = is_array($data['map'] ?? null) ? $data['map'] : [];
        $this->stops = is_array($map['stops'] ?? null) ? $map['stops'] : [];
        $data['path'] = is_array($map['path'] ?? null) ? $map['path'] : [];
        unset($data['map']);

        return $data;
    }

    protected function afterSave(): void
    {
        PsvRouteResource::saveStops($this->record, $this->stops);
        // A published route must stay usable: if an edit broke it, take it back to draft and say why.
        if ($this->record->isPublished() && ($problems = $this->record->fresh()->publishProblems())) {
            $this->record->update(['status' => 'draft']);
            \Filament\Notifications\Notification::make()->title('Route unpublished')->body(implode(' ', $problems))->warning()->send();
        }
    }
}
