<?php

namespace App\Filament\Resources\SettingResource\Pages;

use App\Core\Models\Setting;
use App\Filament\Resources\SettingResource;
use App\Services\Alerts\PaymentAlerts;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Schemas\Components;
use Filament\Schemas\Schema;

class ManageSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string $resource = SettingResource::class;

    protected string $view = 'filament.resources.setting-resource.pages.manage-settings';

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            'phone' => Setting::get('phone', ''),
            'email' => Setting::get('email', ''),
            'whatsapp' => Setting::get('whatsapp', ''),
            'app_name' => Setting::get('app_name', config('app.name')),
            'working_application' => Setting::get('working_application', true),
            'facebook' => Setting::get('facebook', ''),
            'twitter' => Setting::get('twitter', ''),
            'instagram' => Setting::get('instagram', ''),
            'linkedin' => Setting::get('linkedin', ''),
            'youtube' => Setting::get('youtube', ''),
            'alert_emails' => Setting::get(PaymentAlerts::RECIPIENTS_SETTING, ''),
        ]);
    }

    protected function form(Schema $schema): Schema
    {
        return $schema
            ->schema($this->getFormSchema())
            ->statePath('data');
    }

    protected function getFormSchema(): array
    {
        return [
            Components\Section::make(__('system.contact_information'))
                ->icon('heroicon-o-phone')
                ->schema([
                    Forms\Components\TextInput::make('phone')
                        ->label(__('system.phone'))
                        ->tel()
                        ->maxLength(255),
                    Forms\Components\TextInput::make('email')
                        ->label(__('system.email'))
                        ->email()
                        ->maxLength(255),
                    Forms\Components\TextInput::make('whatsapp')
                        ->label(__('system.whatsapp'))
                        ->tel()
                        ->maxLength(255),
                ]),

            Components\Section::make(__('system.payment_alerts'))
                ->icon('heroicon-o-bell-alert')
                ->schema([
                    Forms\Components\TextInput::make(PaymentAlerts::RECIPIENTS_SETTING)
                        ->label(__('system.alert_emails'))
                        ->helperText(__('system.alert_emails_help'))
                        ->maxLength(1000)
                        ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                            foreach (array_filter(array_map('trim', explode(',', (string) $value))) as $email) {
                                if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                                    $fail(__('system.alert_emails_invalid', ['email' => $email]));
                                }
                            }
                        }),
                ]),

            Components\Section::make(__('system.application_settings'))
                ->icon('heroicon-o-window')
                ->schema([
                    Forms\Components\TextInput::make('app_name')
                        ->label(__('system.app_name'))
                        ->required()
                        ->maxLength(255),
                    Forms\Components\Toggle::make('working_application')
                        ->label(__('system.working_application')),
                ]),

            Components\Section::make(__('system.social_links'))
                ->icon('heroicon-o-share')
                ->schema([
                    Forms\Components\TextInput::make('facebook')
                        ->label(__('system.facebook'))
                        ->url()
                        ->maxLength(255),
                    Forms\Components\TextInput::make('twitter')
                        ->label(__('system.twitter'))
                        ->url()
                        ->maxLength(255),
                    Forms\Components\TextInput::make('instagram')
                        ->label(__('system.instagram'))
                        ->url()
                        ->maxLength(255),
                    Forms\Components\TextInput::make('linkedin')
                        ->label(__('system.linkedin'))
                        ->url()
                        ->maxLength(255),
                    Forms\Components\TextInput::make('youtube')
                        ->label(__('system.youtube'))
                        ->url()
                        ->maxLength(255),
                ]),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('save')
                ->label(__('system.save'))
                ->icon('heroicon-o-check')
                ->action(fn () => $this->save())
                ->requiresConfirmation(false),
        ];
    }

    /**
     * Also called by the form itself when someone presses Enter in a field.
     */
    public function save(): void
    {
        foreach ($this->form->getState() as $key => $value) {
            $type = $key === 'working_application' ? 'boolean' : 'string';
            Setting::set($key, $value, $type, $this->getGroupForKey($key));
        }

        Notification::make()
            ->title(__('system.settings_saved_successfully'))
            ->body(__('system.changes_have_been_applied'))
            ->success()
            ->send();
    }

    protected function getGroupForKey(string $key): string
    {
        if (in_array($key, ['phone', 'email', 'whatsapp'])) {
            return 'contact';
        }
        if (in_array($key, ['app_name', 'working_application'])) {
            return 'application';
        }
        if (in_array($key, ['facebook', 'twitter', 'instagram', 'linkedin', 'youtube'])) {
            return 'social';
        }
        if ($key === PaymentAlerts::RECIPIENTS_SETTING) {
            return 'alerts';
        }
        return 'general';
    }
}

