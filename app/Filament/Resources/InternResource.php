<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\GuardsWorkerRecords;
use App\Filament\Concerns\OpensWorkerAccounts;
use App\Filament\Concerns\ScopesToManagedCompanies;
use App\Filament\Forms\Components\MasterFacePhotoField;
use App\Filament\Resources\InternResource\Pages;
use App\Filament\Resources\ShiftSchedules\ShiftScheduleResource;
use App\Models\Employee;
use App\Models\Intern;
use App\Models\User;
use App\Services\InternCertificate;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rules\Unique;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

class InternResource extends Resource
{
    use GuardsWorkerRecords;
    use OpensWorkerAccounts;
    use ScopesToManagedCompanies;

    protected static ?string $model = Intern::class;

    /**
     * Common fields of study offered while typing "Jurusan"; any other value is accepted.
     *
     * @var list<string>
     */
    private const MAJOR_SUGGESTIONS = [
        'Rekayasa Perangkat Lunak (RPL)',
        'Teknik Komputer dan Jaringan (TKJ)',
        'Desain Komunikasi Visual (DKV)',
        'Multimedia',
        'Akuntansi',
        'Manajemen Perkantoran',
        'Bisnis Daring dan Pemasaran',
        'IPA',
        'IPS',
        'Sistem Informasi',
        'Teknik Informatika',
        'Ilmu Komputer',
        'Manajemen',
        'Ilmu Komunikasi',
    ];

    protected static ?string $modelLabel = 'Magang';

    protected static ?string $pluralModelLabel = 'Data Magang';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-academic-cap';

    protected static string|UnitEnum|null $navigationGroup = 'Manajemen SDM';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return static::canManageWorkerData();
    }

    public static function canCreate(): bool
    {
        return static::canManageWorkerData('Create');
    }

    public static function canEdit(Model $record): bool
    {
        return static::canManageWorkerProfile($record, 'Update');
    }

    public static function canDelete(Model $record): bool
    {
        return static::canManageWorkerProfile($record, 'Delete');
    }

    public static function canDeleteAny(): bool
    {
        return static::canManageWorkerData('DeleteAny');
    }

    public static function getEloquentQuery(): Builder
    {
        return static::scopeToManagedWorkers(parent::getEloquentQuery()->with(['user.roles', 'user.employee', 'user.intern', 'user.freelancer']));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(['default' => 1, 'lg' => 3])
                    ->columnSpanFull()
                    ->schema([
                        Group::make([
                            Section::make('Data Diri')
                                ->icon('heroicon-o-user')
                                ->columns(2)
                                ->schema([
                                    TextInput::make('nis')
                                        ->label('NIS / ID Magang')
                                        ->required()
                                        ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get): Unique => static::uniqueWithinTenant($rule, $get('company_id')))
                                        ->maxLength(50),

                                    TextInput::make('full_name')
                                        ->label('Nama Lengkap')
                                        ->required()
                                        ->maxLength(255),

                                    TextInput::make('email')
                                        ->label('Email')
                                        ->email()
                                        ->maxLength(255),

                                    TextInput::make('phone')
                                        ->label('Telepon')
                                        ->tel()
                                        ->maxLength(50)
                                        ->rules([static::uniqueWorkerPhoneRule()]),

                                    TextInput::make('institution')
                                        ->label('Asal Sekolah / Kampus')
                                        ->required()
                                        ->maxLength(255),

                                    TextInput::make('major')
                                        ->label('Jurusan')
                                        ->placeholder('Contoh: RPL, Akuntansi, Sistem Informasi, IPA')
                                        ->datalist(static::MAJOR_SUGGESTIONS)
                                        ->maxLength(255),

                                    TextInput::make('position')
                                        ->label('Posisi')
                                        ->placeholder('Contoh: IT Support')
                                        ->helperText('Tercetak di sertifikat magang. Tanpa posisi, sertifikat tidak bisa diunduh.')
                                        ->maxLength(255)
                                        ->columnSpanFull(),
                                ]),

                            Section::make('Penempatan')
                                ->icon('heroicon-o-building-office-2')
                                ->columns(2)
                                ->schema([
                                    Select::make('mentor_id')
                                        ->label('Mentor')
                                        ->relationship('mentor', 'full_name', function ($query, Get $get, ?Intern $record) {
                                            // Keep the currently assigned person selectable even after they resign,
                                            // otherwise existing records fail validation on save.
                                            $query->where(function ($available) use ($record) {
                                                $available->whereNotIn('status', ['inactive', 'resigned']);

                                                if ($record?->mentor_id) {
                                                    $available->orWhere('id', $record->mentor_id);
                                                }
                                            });

                                            if ($companyId = $get('company_id')) {
                                                $query->where('company_id', $companyId);
                                            }

                                            static::scopeToManagedWorkers($query);
                                        })
                                        ->getOptionLabelFromRecordUsing(fn (Employee $record) => "{$record->nip} - {$record->full_name}")
                                        ->helperText('Badan usaha dan divisi ikut terisi.')
                                        ->searchable()
                                        ->preload()
                                        ->live()
                                        ->afterStateUpdated(function (Set $set, ?string $state) {
                                            if (! $state) {
                                                return;
                                            }

                                            $employee = Employee::find($state);
                                            if ($employee) {
                                                $set('company_id', $employee->company_id);
                                                $set('division_id', $employee->division_id);
                                            }
                                        })
                                        ->nullable()
                                        ->columnSpanFull(),

                                    Select::make('company_id')
                                        ->label('Badan Usaha')
                                        ->options(fn (): array => static::placeableCompanyOptions())
                                        ->required()
                                        ->live()
                                        ->afterStateUpdated(function ($set): void {
                                            $set('division_id', null);
                                            $set('shift_id', null);
                                        }),

                                    Select::make('division_id')
                                        ->label('Divisi')
                                        ->options(fn (Get $get): array => static::placeableDivisionOptions($get('company_id')))
                                        ->required(),

                                    Select::make('shift_id')
                                        ->label('Shift Default')
                                        ->options(fn (Get $get, ?Intern $record): array => ShiftScheduleResource::shiftOptions($get('company_id')) + ($record?->shift ? [$record->shift_id => $record->shift->label()] : []))
                                        ->placeholder('Ikut jam kerja badan usaha')
                                        ->nullable()
                                        ->columnSpanFull(),
                                ]),

                            Section::make('Masa Magang')
                                ->icon('heroicon-o-calendar-days')
                                ->columns(3)
                                ->schema([
                                    DatePicker::make('start_date')
                                        ->label('Mulai')
                                        ->native(false),

                                    DatePicker::make('end_date')
                                        ->label('Selesai')
                                        ->native(false)
                                        ->rules([static::contractEndDateRule()]),

                                    Select::make('status')
                                        ->label('Status')
                                        ->options([
                                            'active' => 'Aktif',
                                            'completed' => 'Selesai',
                                            'extended' => 'Diperpanjang',
                                            'terminated' => 'Berhenti',
                                        ])
                                        ->default('active')
                                        ->required(),
                                ]),
                        ])->columnSpan(['lg' => 2]),

                        Group::make([
                            Section::make('Akun')
                                ->icon('heroicon-o-key')
                                ->schema([
                                    Select::make('user_id')
                                        ->label('Akun User')
                                        ->placeholder('Belum ada akun')
                                        ->options(fn (?Intern $record, Get $get): array => static::assignableUserOptions($get('company_id')) + ($record?->user ? [$record->user->getKey() => $record->user->name] : []))
                                        ->helperText('Hanya akun yang belum terhubung ke karyawan, magang, atau freelance lain.')
                                        ->rules([static::linkableAccountRule()])
                                        ->searchable()
                                        ->nullable(),
                                ]),

                            Section::make('Foto Master Wajah')
                                ->icon('heroicon-o-face-smile')
                                ->schema([
                                    MasterFacePhotoField::make('master_face_photo')
                                        ->label('Foto Master Wajah')
                                        ->hiddenLabel(),
                                ]),
                        ])->columnSpan(['lg' => 1]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => static::withWorkHistoryFlag($query))
            ->columns([
                TextColumn::make('nis')
                    ->label('NIS / ID')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('full_name')
                    ->label('Nama Lengkap')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('institution')
                    ->label('Sekolah / Kampus')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('major')
                    ->label('Jurusan')
                    ->searchable()
                    ->sortable()
                    ->placeholder('-'),

                TextColumn::make('position')
                    ->label('Posisi')
                    ->searchable()
                    ->placeholder('-'),

                TextColumn::make('company.name')
                    ->label('Perusahaan')
                    ->sortable()
                    ->searchable(),

                TextColumn::make('division.name')
                    ->label('Divisi')
                    ->sortable()
                    ->searchable(),

                TextColumn::make('mentor.full_name')
                    ->label('Mentor')
                    ->searchable()
                    ->placeholder('-'),

                TextColumn::make('start_date')
                    ->label('Mulai')
                    ->date('d M Y')
                    ->sortable(),

                TextColumn::make('end_date')
                    ->label('Selesai')
                    ->date('d M Y')
                    ->sortable(),

                BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'success' => 'active',
                        'info' => 'completed',
                        'warning' => 'extended',
                        'danger' => 'terminated',
                    ])
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'active' => 'Aktif',
                        'completed' => 'Selesai',
                        'extended' => 'Diperpanjang',
                        'terminated' => 'Berhenti',
                        default => $state,
                    }),

                TextColumn::make('user.email')
                    ->label('Akun User')
                    ->badge()
                    ->color(fn ($state) => $state ? 'success' : 'warning')
                    ->formatStateUsing(fn ($state) => $state ? 'Sudah Punya Akun' : 'Belum Ada Akun')
                    ->searchable(),
            ])
            ->filters([
                SelectFilter::make('company_id')
                    ->label('Badan Usaha')
                    ->relationship('company', 'name', fn (Builder $query) => static::scopeToPlaceableCompanies($query, 'companies.id')),

                SelectFilter::make('division_id')
                    ->label('Divisi')
                    ->relationship('division', 'name', fn (Builder $query) => static::scopeToPlaceableDivisions($query)),

                SelectFilter::make('mentor_id')
                    ->label('Mentor (Karyawan)')
                    ->relationship('mentor', 'full_name', fn (Builder $query) => static::scopeToManagedWorkers($query)),

                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'active' => 'Aktif',
                        'completed' => 'Selesai',
                        'extended' => 'Diperpanjang',
                        'terminated' => 'Berhenti',
                    ]),
            ])
            ->actions([
                static::createAccountAction(),
                Action::make('deleteUser')
                    ->label('Hapus Akun')
                    ->icon('heroicon-o-user-minus')
                    ->color('danger')
                    ->visible(fn (Intern $record): bool => (bool) $record->user_id && static::canManageAccount($record->user, 'Delete'))
                    ->requiresConfirmation()
                    ->modalHeading(fn (Intern $record) => "Hapus Akun User {$record->full_name}")
                    ->modalDescription('Apakah Anda yakin ingin menghapus akun user ini? Pengguna ini tidak akan dapat login lagi ke sistem.')
                    ->action(function (Intern $record) {
                        $user = $record->user;
                        $record->update(['user_id' => null]);
                        $user?->delete();

                        Notification::make()
                            ->title('Akun User Berhasil Dihapus!')
                            ->body("Akun user untuk {$record->full_name} telah dihapus dari sistem.")
                            ->success()
                            ->send();
                    }),

                Action::make('cetakSurat')
                    ->label('Cetak Surat')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->modalHeading('Surat Keterangan Magang')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->modalContent(fn (Intern $record) => view('filament.modals.print-intern', ['record' => $record])),

                Action::make('unduhSertifikat')
                    ->label('Sertifikat')
                    ->icon('heroicon-o-trophy')
                    ->color('gray')
                    ->tooltip('Unduh sertifikat magang (PDF)')
                    ->visible(fn (Intern $record): bool => $record->status === 'completed')
                    ->modalHidden(fn (Intern $record): bool => static::certificateQuestions($record) === [])
                    ->modalHeading(fn (Intern $record): string => "Lengkapi Sertifikat {$record->full_name}")
                    ->modalDescription('Data berikut belum ada. Isi sekali di sini, tersimpan, lalu sertifikat langsung terunduh.')
                    ->modalSubmitActionLabel('Simpan & Unduh')
                    ->schema(fn (Intern $record): array => static::certificateQuestions($record))
                    ->action(function (Intern $record, array $data, InternCertificate $certificate): ?StreamedResponse {
                        if ($internData = array_filter(Arr::only($data, ['position', 'start_date', 'end_date']))) {
                            $record->update($internData);
                        }

                        if (filled($data['intern_certificate_blank'] ?? null) && static::canSetCertificateBlank($record)) {
                            $record->company->tenant->update(['intern_certificate_blank' => $data['intern_certificate_blank']]);
                        }

                        if ($missing = $certificate->missingFor($record)) {
                            Notification::make()
                                ->title('Sertifikat belum bisa dibuat')
                                ->body(static::certificateBlockedReason($record, $missing))
                                ->warning()
                                ->persistent()
                                ->send();

                            return null;
                        }

                        $pdf = $certificate->render($record);

                        return response()->streamDownload(function () use ($pdf): void {
                            echo $pdf;
                        }, $certificate->fileName($record), ['Content-Type' => 'application/pdf']);
                    }),

                EditAction::make(),
                static::workerDeleteAction(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    static::workerDeleteBulkAction(),
                ]),
            ]);
    }

    /**
     * What the "Sertifikat" action asks for before it can make the certificate: only what is missing, and
     * only what this user may fill in. Nothing to ask means the click downloads (or explains) right away.
     *
     * @return list<Component>
     */
    protected static function certificateQuestions(Intern $record): array
    {
        $certificate = app(InternCertificate::class);
        $needsBlank = ! $certificate->hasBlankFor($record);

        // A blank only someone else can upload: asking for the rest would still end without a certificate.
        if (! static::canEdit($record) || ($needsBlank && ! static::canSetCertificateBlank($record))) {
            return [];
        }

        return array_values(array_filter([
            blank($record->position) ? TextInput::make('position')
                ->label('Posisi')
                ->placeholder('Contoh: IT Support')
                ->helperText('Magang sebagai apa; tercetak di sertifikat.')
                ->required()
                ->maxLength(255) : null,

            $record->start_date === null ? DatePicker::make('start_date')
                ->label('Mulai')
                ->native(false)
                ->required() : null,

            $record->end_date === null ? DatePicker::make('end_date')
                ->label('Selesai')
                ->native(false)
                ->required()
                ->minDate(fn (Get $get): mixed => $get('start_date') ?: $record->start_date) : null,

            $needsBlank ? TenantResource::certificateBlankField()
                ->label("Blanko Sertifikat {$record->company->tenant->name}")
                ->required() : null,
        ]));
    }

    /**
     * The blank belongs to the Klien: the platform owner and that Klien's own PIC may set it.
     */
    protected static function canSetCertificateBlank(Intern $record): bool
    {
        $user = auth()->user();
        $tenant = $record->company?->tenant;

        if (! $user instanceof User || $tenant === null) {
            return false;
        }

        return $user->isPlatformAdmin() || ($user->isTenantOwner() && (int) $user->tenant_id === (int) $tenant->getKey());
    }

    /**
     * Why there is no certificate yet, and who can fix it.
     *
     * @param  list<string>  $missing
     */
    protected static function certificateBlockedReason(Intern $record, array $missing): string
    {
        $reason = 'Belum ada: '.implode(', ', $missing).'.';

        if (! app(InternCertificate::class)->hasBlankFor($record) && ! static::canSetCertificateBlank($record)) {
            $tenant = $record->company?->tenant?->name ?? 'klien ini';
            $reason .= " Blanko sertifikat {$tenant} diunggah oleh PIC klien atau Superadmin.";
        }

        return $reason;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInterns::route('/'),
            'create' => Pages\CreateIntern::route('/create'),
            'edit' => Pages\EditIntern::route('/{record}/edit'),
        ];
    }
}
