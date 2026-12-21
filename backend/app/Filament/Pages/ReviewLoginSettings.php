<?php

namespace App\Filament\Pages;

use App\Support\ReviewLogin;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** The sign-in given to Google's and Apple's app reviewers: two made-up numbers that take one fixed code. */
class ReviewLoginSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Store review login';

    protected static ?string $title = 'Store review login';

    protected static ?string $slug = 'review-login';

    protected static ?int $navigationSort = 10;

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill(['enabled' => ReviewLogin::on(), 'code' => null]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Sign-in for app store reviewers')->schema([
                Toggle::make('enabled')->label('Review login is on')
                    ->helperText('On: the two numbers below sign in with the code you set, and no message is sent. Off: they can\'t sign in, and any phone signed in with them is signed out. Turn it on while an app is in review and off afterwards.'),
                TextInput::make('code')->label(ReviewLogin::hasCode() ? 'New code (leave empty to keep the current one)' : 'Code')
                    ->password()->revealable()->autocomplete('off')
                    ->regex('/^\d{6}$/')->validationMessages(['regex' => 'The code is 6 digits.'])
                    ->helperText('6 digits. Avoid easy ones like 123456. The code is not shown again after saving, so note it before you save: you type it into the stores\' "App access" forms.'),
            ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        $state = ! ReviewLogin::hasCode() ? 'No code set yet — the numbers can\'t sign in.'
            : (ReviewLogin::on() ? 'On — the numbers sign in with your code.' : 'Off — the numbers can\'t sign in.');

        return $schema->components([
            Section::make('What to give the stores')->columns(2)->schema([
                Text::make('Status: '.$state)->weight('bold')->columnSpanFull(),
                Text::make('Rider app — phone '.ReviewLogin::RIDER),
                Text::make('Driver app — phone '.ReviewLogin::DRIVER.' (approved, with a test car REVIEW1)'),
                Text::make('These are not real phone numbers. After '.ReviewLogin::MAX_FAILS.' wrong codes in an hour a number locks for the rest of that hour; saving this page unlocks it.')->color('gray')->columnSpanFull(),
            ]),
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Save')->submit('save')])]),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $on = (bool) ($data['enabled'] ?? false);
        $code = filled($data['code'] ?? null) ? (string) $data['code'] : null;
        if ($on && ! $code && ! ReviewLogin::hasCode()) {
            Notification::make()->title('Set a 6-digit code first')->danger()->send();

            return;
        }
        try {
            ReviewLogin::save($on, $code);
        } catch (\RuntimeException $e) {
            Notification::make()->title('Not saved')->body($e->getMessage())->danger()->send();

            return;
        }
        $this->form->fill(['enabled' => $on, 'code' => null]);
        Notification::make()->title($on ? 'Saved — review login is on' : 'Saved — review login is off')->success()->send();
    }
}
