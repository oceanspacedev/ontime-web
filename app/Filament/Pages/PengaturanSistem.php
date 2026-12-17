<?php

namespace App\Filament\Pages;

use App\Models\AppSetting;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use UnitEnum;

/**
 * Platform settings that used to need a change in .env, starting with the Google Maps API key of the
 * location picker. The settings apply to every Klien, so the page is "View:PengaturanSistem" (only the
 * Superadmin by default).
 */
class PengaturanSistem extends Page
{
    protected static ?string $title = 'Pengaturan Sistem';

    protected static ?string $navigationLabel = 'Pengaturan Sistem';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan Sistem';

    protected static ?int $navigationSort = 90;

    protected string $view = 'filament.pages.pengaturan-sistem';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('View:PengaturanSistem');
    }

    public function mount(): void
    {
        $this->form->fill([
            'google_maps_api_key' => AppSetting::get(AppSetting::GOOGLE_MAPS_API_KEY),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Google Maps')
                    ->description('Dipakai peta pemilih titik di Lokasi Absensi dan Badan Usaha (peta, cari alamat, alamat terdeteksi).')
                    ->schema([
                        TextInput::make('google_maps_api_key')
                            ->label('API Key Google Maps')
                            ->password()
                            ->revealable()
                            ->maxLength(255)
                            ->placeholder(fn (): string => filled(config('services.google.maps_key')) ? 'Kosong: memakai key dari .env' : 'Kosong: peta memakai OpenStreetMap')
                            ->helperText('Key ini terlihat di browser. Di Google Cloud Console batasi ke alamat panel (Websites) dan ke Maps JavaScript API, Places API (New), dan Geocoding API, serta aktifkan billing.'),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $data = $this->form->getState();

        AppSetting::put(AppSetting::GOOGLE_MAPS_API_KEY, $data['google_maps_api_key'] ?? null);

        Notification::make()
            ->title('Pengaturan disimpan')
            ->body(AppSetting::googleMapsApiKey() ? 'Peta lokasi memakai Google Maps.' : 'Peta lokasi memakai OpenStreetMap.')
            ->success()
            ->send();
    }

    /**
     * Where the key in use comes from, shown under the form.
     */
    public function getGoogleMapsKeySource(): string
    {
        return match (true) {
            filled(AppSetting::get(AppSetting::GOOGLE_MAPS_API_KEY)) => 'Key dari halaman ini sedang dipakai.',
            filled(config('services.google.maps_key')) => 'Key dari .env (GOOGLE_MAPS_API_KEY) sedang dipakai.',
            default => 'Belum ada key: peta memakai OpenStreetMap.',
        };
    }
}
