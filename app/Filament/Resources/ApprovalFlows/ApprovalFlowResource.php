<?php

namespace App\Filament\Resources\ApprovalFlows;

use App\Enums\SystemRole;
use App\Filament\Concerns\ScopesToManagedCompanies;
use App\Filament\Resources\ApprovalFlows\Pages\CreateApprovalFlow;
use App\Filament\Resources\ApprovalFlows\Pages\EditApprovalFlow;
use App\Filament\Resources\ApprovalFlows\Pages\ListApprovalFlows;
use App\Filament\Resources\ApprovalFlows\RelationManagers\DivisionApprovalFlowsRelationManager;
use App\Models\ApprovalFlow;
use App\Models\Company;
use App\Services\ApprovalFlowService;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Models\Role;
use UnitEnum;

class ApprovalFlowResource extends Resource
{
    use ScopesToManagedCompanies;

    protected static ?string $model = Company::class;

    protected static ?string $slug = 'approval-flows';

    protected static ?string $modelLabel = 'Alur Persetujuan';

    protected static ?string $pluralModelLabel = 'Alur Persetujuan Perusahaan';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-path';

    protected static string|UnitEnum|null $navigationGroup = 'Persetujuan (Inbox)';

    protected static ?int $navigationSort = 2;

    /**
     * The flows are kept per company, but their permissions are "Action:ApprovalFlow".
     */
    public static function permissionFor(string $action): string
    {
        return $action.':ApprovalFlow';
    }

    public static function canViewAny(): bool
    {
        return static::canManageCompanyData();
    }

    public static function canCreate(): bool
    {
        return static::canManageCompanyData('Create');
    }

    public static function canEdit(Model $record): bool
    {
        return static::canManageCompanyData('Update');
    }

    public static function canDelete(Model $record): bool
    {
        return static::canManageCompanyData('Delete');
    }

    public static function canDeleteAny(): bool
    {
        return static::canManageCompanyData('DeleteAny');
    }

    public static function getEloquentQuery(): Builder
    {
        return static::scopeToManagedCompanies(parent::getEloquentQuery(), 'companies.id');
    }

    public static function form(Schema $schema): Schema
    {
        $tab = fn (string $requestType, string $field, Heroicon $icon): Tab => Tab::make(ApprovalFlowService::requestTypeLabel($requestType))
            ->icon($icon)
            ->badge(fn (Get $get): int => count($get($field) ?? []))
            ->schema([static::getStepRepeaterSchema($field)]);

        return $schema
            ->components([
                Section::make()
                    ->columnSpanFull()
                    ->columns(['default' => 1, 'lg' => 2])
                    ->schema([
                        Select::make('company_id')
                            ->label('Badan usaha')
                            ->placeholder('Pilih badan usaha')
                            ->options(fn (string $operation): array => $operation === 'create' ? static::companiesWithoutFlowOptions() : static::managedCompanyOptions(activeOnly: false))
                            ->searchable()
                            ->required()
                            ->live()
                            ->disabledOn('edit')
                            ->dehydrated()
                            ->default(fn () => request()->query('company_id'))
                            ->helperText(fn (string $operation): ?string => $operation === 'create' && static::companiesWithoutFlowOptions() === []
                                ? 'Semua badan usaha sudah punya alur. Ubah alurnya dari daftar.'
                                : null),
                        Text::make('Berlaku untuk semua divisi, kecuali divisi yang punya aturan sendiri di bagian Aturan per Divisi.')
                            ->color('gray'),
                    ]),

                Tabs::make('ApprovalFlows')
                    ->columnSpanFull()
                    ->tabs([
                        $tab('leave', 'leave_steps', Heroicon::OutlinedCalendarDays),
                        $tab('overtime', 'overtime_steps', Heroicon::OutlinedClock),
                        $tab('correction', 'correction_steps', Heroicon::OutlinedPencilSquare),
                        $tab('resignation', 'resignation_steps', Heroicon::OutlinedArrowRightStartOnRectangle),
                        $tab('geofence', 'geofence_steps', Heroicon::OutlinedMapPin),
                        $tab('shift_swap', 'shift_swap_steps', Heroicon::OutlinedArrowsRightLeft),
                    ]),
            ]);
    }

    /**
     * Companies the current user manages that have no company-wide flow yet; creating one for a
     * company that already has a flow would replace it.
     *
     * @return array<int, string>
     */
    public static function companiesWithoutFlowOptions(): array
    {
        $withFlow = ApprovalFlow::companyWide()->distinct()->pluck('company_id')->all();

        return collect(static::managedCompanyOptions())->except($withFlow)->all();
    }

    /**
     * Only roles that can act on a stage (they hold the approval inbox, "View:ApprovalSaya"); any other
     * role would leave requests stuck there. The Superadmin is never a stage.
     *
     * @return array<string, string>
     */
    public static function approverRoleOptions(): array
    {
        return Role::query()
            ->where('name', '!=', SystemRole::Superadmin->value)
            ->whereHas('permissions', fn (Builder $permissions) => $permissions->where('name', 'View:ApprovalSaya'))
            ->orderBy('name')
            ->pluck('name', 'name')
            ->all();
    }

    /**
     * The stages of one request type, in order. Each stage is approved by a role or by one user.
     */
    public static function getStepRepeaterSchema(string $name): Repeater
    {
        return Repeater::make($name)
            ->label('Tahap approval')
            ->hiddenLabel()
            ->schema([
                Grid::make(['default' => 1, '@lg' => 3])
                    ->gridContainer()
                    ->schema([
                        TextInput::make('name')
                            ->label('Nama tahap')
                            ->placeholder('Persetujuan Manager')
                            ->required(),

                        ToggleButtons::make('approver_type')
                            ->label('Disetujui oleh')
                            ->options([
                                'role' => 'Role',
                                'user' => 'User tertentu',
                            ])
                            ->grouped()
                            ->default('role')
                            ->required()
                            ->live(),

                        Select::make('approver_role')
                            ->label('Role')
                            ->placeholder('Pilih role')
                            ->options(fn (): array => static::approverRoleOptions())
                            ->default('Approver')
                            ->live()
                            ->visible(fn (Get $get): bool => $get('approver_type') !== 'user')
                            ->required(fn (Get $get): bool => $get('approver_type') !== 'user')
                            ->helperText(fn (Get $get, ?string $state): ?string => filled($state) && ! ApprovalFlowService::hasHolderForRole($state, $get('../../company_id'), $get('../../division_id'))
                                ? 'Belum ada pengguna aktif dengan role ini, pengajuan akan tertahan.'
                                : null),

                        Select::make('user_id')
                            ->label('User')
                            ->placeholder('Pilih user')
                            ->options(fn (Get $get): array => ApprovalFlowService::approverUserOptions($get('../../company_id')))
                            ->searchable()
                            ->visible(fn (Get $get): bool => $get('approver_type') === 'user')
                            ->required(fn (Get $get): bool => $get('approver_type') === 'user'),
                    ]),
            ])
            ->itemLabel(fn (array $state): ?string => $state['name'] ?? null)
            ->default([
                [
                    'name' => 'Persetujuan Approver',
                    'approver_type' => 'role',
                    'approver_role' => 'Approver',
                ],
            ])
            ->addActionLabel('Tambah tahap')
            ->minItems(1)
            ->validationMessages([
                'min' => 'Minimal 1 tahap approval.',
            ])
            ->reorderable();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Nama Badan Usaha')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('code')
                    ->label('Kode')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('leave_steps')
                    ->label('Tahap Cuti / Izin')
                    ->badge()
                    ->state(fn (Company $record): string => $record->approvalFlows()->companyWide()->where('request_type', 'leave')->count().' Tahap')
                    ->color('info'),

                TextColumn::make('overtime_steps')
                    ->label('Tahap Lembur')
                    ->badge()
                    ->state(fn (Company $record): string => $record->approvalFlows()->companyWide()->where('request_type', 'overtime')->count().' Tahap')
                    ->color('warning'),

                TextColumn::make('correction_steps')
                    ->label('Tahap Koreksi Absensi')
                    ->badge()
                    ->state(fn (Company $record): string => $record->approvalFlows()->companyWide()->where('request_type', 'correction')->count().' Tahap')
                    ->color('success'),

                TextColumn::make('resignation_steps')
                    ->label('Tahap Pengunduran Diri')
                    ->badge()
                    ->state(fn (Company $record): string => $record->approvalFlows()->companyWide()->where('request_type', 'resignation')->count().' Tahap')
                    ->color('danger'),

                TextColumn::make('geofence_steps')
                    ->label('Tahap Luar Geofence')
                    ->badge()
                    ->state(fn (Company $record): string => $record->approvalFlows()->companyWide()->where('request_type', 'geofence')->count().' Tahap')
                    ->color('warning'),

                TextColumn::make('shift_swap_steps')
                    ->label('Tahap Tukar Shift')
                    ->badge()
                    ->state(fn (Company $record): string => $record->approvalFlows()->companyWide()->where('request_type', 'shift_swap')->count().' Tahap')
                    ->color('info'),

                TextColumn::make('staffing')
                    ->label('Pemegang Tahap')
                    ->badge()
                    ->state(function (Company $record): string {
                        $count = count(ApprovalFlowService::unstaffedStages($record));

                        return $count === 0 ? 'Lengkap' : "{$count} tahap tanpa pemegang";
                    })
                    ->color(fn (string $state): string => $state === 'Lengkap' ? 'success' : 'danger')
                    ->tooltip(fn (Company $record): ?string => collect(ApprovalFlowService::unstaffedStages($record))
                        ->map(fn (array $stage): string => ApprovalFlowService::requestTypeLabel($stage['request_type'])." · {$stage['stage']} ({$stage['who']})")
                        ->implode("\n") ?: null),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('Atur Alur Approval')
                    ->icon('heroicon-o-pencil-square'),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            DivisionApprovalFlowsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListApprovalFlows::route('/'),
            'create' => CreateApprovalFlow::route('/create'),
            'edit' => EditApprovalFlow::route('/{record}/edit'),
        ];
    }
}
