<?php

namespace Tests\Feature;

use App\Enums\DataScope;
use App\Filament\Imports\EmployeeImporter;
use App\Filament\Imports\FreelancerImporter;
use App\Filament\Imports\InternImporter;
use App\Models\Company;
use App\Models\Division;
use App\Models\Employee;
use App\Models\Freelancer;
use App\Models\Intern;
use App\Models\JobLevel;
use App\Models\JobTitle;
use App\Models\User;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * "Create:…" opens the worker import for adding workers; a row that matches a worker already on file
 * changes that worker, so it also needs "Update:…".
 */
class WorkerImportPermissionTest extends TestCase
{
    use RefreshDatabase;

    private const UPDATE_REFUSED = 'Anda tidak memiliki izin untuk mengubah data yang sudah ada.';

    private Company $company;

    private Division $division;

    private User $creator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'CV Top Selular', 'code' => 'TOP', 'is_active' => true]);
        $this->division = Division::create(['company_id' => $this->company->id, 'name' => 'DEPO BANDUNG', 'is_active' => true]);
        JobLevel::create(['name' => 'STAFF', 'level_order' => 1]);

        $role = Role::findOrCreate('HRD Input', 'web');
        $role->syncPermissions(array_map(
            fn (string $name): Permission => Permission::findOrCreate($name, 'web'),
            ['ViewAny:Employee', 'Create:Employee', 'ViewAny:Intern', 'Create:Intern', 'ViewAny:Freelancer', 'Create:Freelancer'],
        ));

        $this->creator = User::factory()->create();
        $this->creator->assignRole('HRD Input');
        $this->creator->grantDataAccess(DataScope::Companies, companyIds: [$this->company->id]);
    }

    public function test_employee_import_adds_new_rows_but_leaves_existing_employees_alone(): void
    {
        $existing = Employee::create([
            'company_id' => $this->company->id,
            'division_id' => $this->division->id,
            'job_level_id' => JobLevel::first()->id,
            'job_title_id' => JobTitle::create(['name' => 'SALES', 'division_id' => $this->division->id])->id,
            'nip' => 'NIP-LAMA',
            'full_name' => 'BUDI LAMA',
            'status' => 'active',
        ]);
        $columns = ['nip' => 'NIP', 'full_name' => 'Nama Lengkap', 'company' => 'Badan Usaha', 'division' => 'Divisi', 'job_level' => 'Level Jabatan', 'job_title' => 'Posisi'];
        $row = fn (string $nip, string $name): array => ['NIP' => $nip, 'Nama Lengkap' => $name, 'Badan Usaha' => 'TOP', 'Divisi' => 'DEPO BANDUNG', 'Level Jabatan' => 'STAFF', 'Posisi' => 'SALES'];

        $this->import(EmployeeImporter::class, $columns, $row('NIP-BARU', 'SITI BARU'));
        $this->assertImportRefused(EmployeeImporter::class, $columns, $row('NIP-LAMA', 'BUDI DIUBAH'));

        $this->assertSame('SITI BARU', Employee::where('nip', 'NIP-BARU')->value('full_name'));
        $this->assertSame('BUDI LAMA', $existing->fresh()->full_name);
    }

    public function test_intern_import_adds_new_rows_but_leaves_existing_interns_alone(): void
    {
        $existing = Intern::create(['company_id' => $this->company->id, 'division_id' => $this->division->id, 'nis' => 'MG-LAMA', 'full_name' => 'MAGANG LAMA', 'institution' => 'SMK Lama', 'status' => 'active']);
        $columns = ['nis' => 'NIS', 'full_name' => 'Nama Lengkap', 'institution' => 'Institusi', 'company' => 'Badan Usaha', 'division' => 'Divisi', 'status' => 'Status'];
        $row = fn (string $nis, string $name): array => ['NIS' => $nis, 'Nama Lengkap' => $name, 'Institusi' => 'SMK Test', 'Badan Usaha' => 'TOP', 'Divisi' => 'DEPO BANDUNG', 'Status' => 'Aktif'];

        $this->import(InternImporter::class, $columns, $row('MG-BARU', 'MAGANG BARU'));
        $this->assertImportRefused(InternImporter::class, $columns, $row('MG-LAMA', 'MAGANG DIUBAH'));

        $this->assertSame('MAGANG BARU', Intern::where('nis', 'MG-BARU')->value('full_name'));
        $this->assertSame(['MAGANG LAMA', 'SMK Lama'], [$existing->fresh()->full_name, $existing->fresh()->institution]);
    }

    public function test_freelancer_import_adds_new_rows_but_leaves_existing_freelancers_alone(): void
    {
        $existing = Freelancer::create(['company_id' => $this->company->id, 'division_id' => $this->division->id, 'freelancer_number' => 'FL-LAMA', 'full_name' => 'KRU LAMA', 'status' => 'active']);
        $columns = ['freelancer_number' => 'Nomor Freelance', 'full_name' => 'Nama Lengkap', 'company' => 'Badan Usaha', 'division' => 'Divisi'];
        $row = fn (string $number, string $name): array => ['Nomor Freelance' => $number, 'Nama Lengkap' => $name, 'Badan Usaha' => 'TOP', 'Divisi' => 'DEPO BANDUNG'];

        $this->import(FreelancerImporter::class, $columns, $row('FL-BARU', 'KRU BARU'));
        $this->assertImportRefused(FreelancerImporter::class, $columns, $row('FL-LAMA', 'KRU DIUBAH'));

        $this->assertSame('KRU BARU', Freelancer::where('freelancer_number', 'FL-BARU')->value('full_name'));
        $this->assertSame('KRU LAMA', $existing->fresh()->full_name);
    }

    public function test_update_permission_lets_the_import_change_existing_workers(): void
    {
        Role::findByName('HRD Input', 'web')->givePermissionTo(Permission::findOrCreate('Update:Freelancer', 'web'));
        $existing = Freelancer::create(['company_id' => $this->company->id, 'division_id' => $this->division->id, 'freelancer_number' => 'FL-LAMA', 'full_name' => 'KRU LAMA', 'status' => 'active']);

        $this->import(
            FreelancerImporter::class,
            ['freelancer_number' => 'Nomor Freelance', 'full_name' => 'Nama Lengkap', 'company' => 'Badan Usaha', 'division' => 'Divisi'],
            ['Nomor Freelance' => 'FL-LAMA', 'Nama Lengkap' => 'KRU DIUBAH', 'Badan Usaha' => 'TOP', 'Divisi' => 'DEPO BANDUNG'],
        );

        $this->assertSame('KRU DIUBAH', $existing->fresh()->full_name);
    }

    /**
     * @param  class-string  $importer
     * @param  array<string, string>  $columns
     * @param  array<string, string>  $row
     */
    private function import(string $importer, array $columns, array $row): void
    {
        $import = Import::create(['file_name' => 'data.csv', 'file_path' => 'data.csv', 'importer' => $importer, 'total_rows' => 1, 'user_id' => $this->creator->id]);

        ($import->getImporter($columns, []))($row);
    }

    /**
     * @param  class-string  $importer
     * @param  array<string, string>  $columns
     * @param  array<string, string>  $row
     */
    private function assertImportRefused(string $importer, array $columns, array $row): void
    {
        try {
            $this->import($importer, $columns, $row);
            $this->fail('A row matching an existing worker was imported without "Update" permission.');
        } catch (RowImportFailedException $exception) {
            $this->assertSame(self::UPDATE_REFUSED, $exception->getMessage());
        }
    }
}
