<?php

namespace Tests\Feature;

use App\Filament\Resources\InternResource\Pages\ListInterns;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Models\Company;
use App\Models\Division;
use App\Models\Intern;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InternCertificate;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InternCertificateTest extends TestCase
{
    use RefreshDatabase;

    protected User $superadmin;

    protected Tenant $tenant;

    protected Company $company;

    protected Division $division;

    protected function setUp(): void
    {
        parent::setUp();

        Role::create(['name' => 'Superadmin']);

        $this->superadmin = User::factory()->create();
        $this->superadmin->assignRole('Superadmin');

        Storage::fake(config('filesystems.default'));

        $this->tenant = Tenant::factory()->create([
            'name' => 'Ocean Space Group',
            'intern_certificate_blank' => $this->storeBlank('certificate-blanks/osg.png', [250, 250, 245]),
        ]);

        $this->company = Company::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'COMP1',
            'name' => 'PT Tech Indonesia',
            'is_active' => true,
        ]);

        $this->division = Division::create([
            'company_id' => $this->company->id,
            'name' => 'IT',
            'code' => 'IT',
            'is_active' => true,
        ]);
    }

    /**
     * Store a plain blank of the expected size on the default disk and return its path.
     *
     * @param  array{0: int, 1: int, 2: int}  $color
     */
    private function storeBlank(string $path, array $color): string
    {
        $blank = imagecreatetruecolor(InternCertificate::BLANK_WIDTH, InternCertificate::BLANK_HEIGHT);
        imagefill($blank, 0, 0, imagecolorallocate($blank, ...$color));

        ob_start();
        imagepng($blank);
        Storage::disk(config('filesystems.default'))->put($path, (string) ob_get_clean());

        return $path;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function intern(array $attributes = []): Intern
    {
        static $sequence = 0;

        return Intern::create($attributes + [
            'company_id' => $this->company->id,
            'division_id' => $this->division->id,
            'nis' => 'MG-'.++$sequence,
            'full_name' => 'Hamami Hamzah',
            'institution' => 'Universitas Indonesia',
            'position' => 'IT Support',
            'start_date' => '2026-02-09',
            'end_date' => '2026-05-09',
            'status' => 'completed',
        ]);
    }

    public function test_it_renders_a_one_page_pdf_from_the_master_blank(): void
    {
        $pdf = app(InternCertificate::class)->render($this->intern());

        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        $this->assertStringContainsString('/Count 1', $pdf);
        $this->assertStringContainsString('/Filter /DCTDecode', $pdf);

        // The cross-reference table must point at the objects, or readers refuse the file.
        $this->assertSame(1, preg_match('/startxref\n(\d+)\n%%EOF/', $pdf, $match));
        $this->assertSame('xref', substr($pdf, (int) $match[1], 4));

        // The page is the blank at twice its size, not an empty canvas.
        $this->assertSame(1, preg_match('/stream\n(\xFF\xD8.*\xFF\xD9)\nendstream/s', $pdf, $image));
        $this->assertSame([3072, 2048], array_slice(getimagesizefromstring($image[1]), 0, 2));
    }

    public function test_the_content_follows_the_intern(): void
    {
        $certificate = app(InternCertificate::class);

        $first = $certificate->render($this->intern());
        $sameAgain = $certificate->render($this->intern());
        $otherName = $certificate->render($this->intern(['full_name' => 'Siti Rahmawati']));
        $otherPosition = $certificate->render($this->intern(['position' => 'Graphic Designer']));

        $this->assertSame($first, $sameAgain);
        $this->assertNotSame($first, $otherName);
        $this->assertNotSame($first, $otherPosition);
    }

    public function test_long_values_still_render(): void
    {
        $pdf = app(InternCertificate::class)->render($this->intern([
            'position' => 'Digital Marketing & Creative Content Production Specialist',
            'full_name' => 'MUHAMMAD RIZKY ALFARIZI NUR RAMADHAN PUTRA PRATAMA',
        ]));

        $this->assertStringStartsWith('%PDF-1.4', $pdf);
    }

    public function test_file_name_uses_the_interns_name(): void
    {
        $certificate = app(InternCertificate::class);

        $this->assertSame('Sertifikat_Magang_Hamami_Hamzah.pdf', $certificate->fileName($this->intern()));
        $this->assertSame('Sertifikat_Magang_Siti_Nur_Aini.pdf', $certificate->fileName($this->intern(['full_name' => "  SITI NUR 'AINI "])));
    }

    public function test_only_a_completed_internship_with_a_position_and_both_dates_gets_a_certificate(): void
    {
        $certificate = app(InternCertificate::class);

        $this->assertTrue($certificate->canBeIssuedFor($this->intern()));
        $this->assertFalse($certificate->canBeIssuedFor($this->intern(['status' => 'active'])));
        $this->assertFalse($certificate->canBeIssuedFor($this->intern(['status' => 'terminated'])));
        $this->assertFalse($certificate->canBeIssuedFor($this->intern(['position' => null])));
        $this->assertFalse($certificate->canBeIssuedFor($this->intern(['position' => '  '])));
        $this->assertFalse($certificate->canBeIssuedFor($this->intern(['start_date' => null])));
        $this->assertFalse($certificate->canBeIssuedFor($this->intern(['end_date' => null])));

        $this->expectException(RuntimeException::class);
        $certificate->render($this->intern(['status' => 'active']));
    }

    public function test_the_intern_list_downloads_the_certificate(): void
    {
        $this->actingAs($this->superadmin);

        $completed = $this->intern();
        $active = $this->intern(['status' => 'active']);

        Livewire::test(ListInterns::class)
            ->assertActionVisible(TestAction::make('unduhSertifikat')->table($completed))
            ->assertActionHidden(TestAction::make('unduhSertifikat')->table($active))
            ->callAction(TestAction::make('unduhSertifikat')->table($completed))
            ->assertFileDownloaded('Sertifikat_Magang_Hamami_Hamzah.pdf');
    }

    public function test_each_klien_gets_its_own_blank(): void
    {
        $certificate = app(InternCertificate::class);

        $otherTenant = Tenant::factory()->create([
            'name' => 'PT Mari Sukses Gemilang',
            'intern_certificate_blank' => $this->storeBlank('certificate-blanks/msg.png', [20, 90, 60]),
        ]);
        $otherCompany = Company::create(['tenant_id' => $otherTenant->id, 'code' => 'MSG', 'name' => 'PT MARI SUKSES GEMILANG', 'is_active' => true]);
        $otherDivision = Division::create(['company_id' => $otherCompany->id, 'name' => 'IT', 'code' => 'IT', 'is_active' => true]);

        $pageColor = function (string $pdf): int {
            preg_match('/stream\n(\xFF\xD8.*\xFF\xD9)\nendstream/s', $pdf, $image);

            return imagecolorat(imagecreatefromstring($image[1]), 10, 10);
        };

        $ours = $pageColor($certificate->render($this->intern()));
        $theirs = $pageColor($certificate->render($this->intern(['company_id' => $otherCompany->id, 'division_id' => $otherDivision->id])));

        $this->assertGreaterThan(200, ($ours >> 16) & 0xFF);
        $this->assertLessThan(80, ($theirs >> 16) & 0xFF);
    }

    public function test_the_klien_can_issue_under_another_name(): void
    {
        $certificate = app(InternCertificate::class);
        $underOwnName = $certificate->render($this->intern());

        $this->tenant->update(['intern_certificate_name' => 'Samudra Raya Holding']);
        $underOtherName = $certificate->render($this->intern());

        // Typing the Klien's own name changes nothing: the default already prints it.
        $this->tenant->update(['intern_certificate_name' => 'Ocean Space Group']);
        $underSameName = $certificate->render($this->intern());

        $this->assertNotSame($underOwnName, $underOtherName);
        $this->assertSame($underOwnName, $underSameName);
    }

    public function test_the_klien_form_saves_the_certificate_name(): void
    {
        $this->actingAs($this->superadmin);

        Livewire::test(EditTenant::class, ['record' => $this->tenant->id])
            ->fillForm(['intern_certificate_name' => 'Ocean Space Group'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Ocean Space Group', $this->tenant->fresh()->intern_certificate_name);
    }

    public function test_a_klien_without_a_blank_gets_no_certificate(): void
    {
        $this->actingAs($this->superadmin);
        $this->tenant->update(['intern_certificate_blank' => null]);

        $intern = $this->intern();
        $certificate = app(InternCertificate::class);

        $this->assertFalse($certificate->canBeIssuedFor($intern->fresh()));
        $this->assertSame(['blanko sertifikat di data Klien'], $certificate->missingFor($intern->fresh()));

        // The Superadmin may set a Klien's blank, so the button asks for it and then downloads.
        Livewire::test(ListInterns::class)
            ->callAction(TestAction::make('unduhSertifikat')->table($intern), [
                'intern_certificate_blank' => UploadedFile::fake()->image('blanko.png', 1536, 1024),
            ])
            ->assertHasNoFormErrors()
            ->assertFileDownloaded('Sertifikat_Magang_Hamami_Hamzah.pdf');

        $this->assertStringStartsWith('certificate-blanks/', (string) $this->tenant->fresh()->intern_certificate_blank);
    }

    public function test_the_button_refuses_a_blank_of_the_wrong_shape(): void
    {
        $this->actingAs($this->superadmin);
        $this->tenant->update(['intern_certificate_blank' => null]);

        Livewire::test(ListInterns::class)
            ->callAction(TestAction::make('unduhSertifikat')->table($this->intern()), [
                'intern_certificate_blank' => UploadedFile::fake()->image('potret.png', 1024, 1536),
            ])
            ->assertHasFormErrors(['intern_certificate_blank'])
            ->assertNoFileDownloaded();

        $this->assertNull($this->tenant->fresh()->intern_certificate_blank);
    }

    public function test_a_blank_nobody_here_can_upload_is_explained_instead_of_asked_for(): void
    {
        $this->actingAs($this->superadmin);

        // A badan usaha without a Klien has nowhere to keep a blank.
        $this->company->update(['tenant_id' => null]);
        $intern = $this->intern(['position' => null]);

        Livewire::test(ListInterns::class)
            ->callAction(TestAction::make('unduhSertifikat')->table($intern))
            ->assertNotified('Sertifikat belum bisa dibuat')
            ->assertNoFileDownloaded();
    }

    public function test_a_blank_whose_file_is_gone_counts_as_missing(): void
    {
        Storage::disk(config('filesystems.default'))->delete('certificate-blanks/osg.png');

        $this->assertSame(['blanko sertifikat di data Klien'], app(InternCertificate::class)->missingFor($this->intern()));
    }

    public function test_the_klien_form_stores_the_blank_and_refuses_a_wrong_shape(): void
    {
        $this->actingAs($this->superadmin);
        $this->tenant->update(['intern_certificate_blank' => null]);

        Livewire::test(EditTenant::class, ['record' => $this->tenant->id])
            ->fillForm(['intern_certificate_blank' => UploadedFile::fake()->image('potret.png', 1024, 1536)])
            ->call('save')
            ->assertHasFormErrors(['intern_certificate_blank']);

        Livewire::test(EditTenant::class, ['record' => $this->tenant->id])
            ->fillForm(['intern_certificate_blank' => UploadedFile::fake()->image('blanko.png', 1536, 1024)])
            ->call('save')
            ->assertHasNoFormErrors();

        $stored = $this->tenant->fresh()->intern_certificate_blank;

        $this->assertStringStartsWith('certificate-blanks/', (string) $stored);
        Storage::disk(config('filesystems.default'))->assertExists($stored);
    }

    public function test_the_klien_form_replaces_an_existing_blank(): void
    {
        $this->actingAs($this->superadmin);

        Livewire::test(EditTenant::class, ['record' => $this->tenant->id])
            ->set('data.intern_certificate_blank', [])
            ->set('data.intern_certificate_blank', [UploadedFile::fake()->image('baru.png', 1536, 1024)])
            ->call('save')
            ->assertHasNoFormErrors();

        $stored = $this->tenant->fresh()->intern_certificate_blank;

        $this->assertStringStartsWith('certificate-blanks/', (string) $stored);
        $this->assertNotSame('certificate-blanks/osg.png', $stored);
    }

    public function test_the_button_asks_for_a_missing_position_saves_it_and_downloads(): void
    {
        $this->actingAs($this->superadmin);

        $withoutPosition = $this->intern(['position' => null, 'end_date' => null]);

        Livewire::test(ListInterns::class)
            ->assertActionVisible(TestAction::make('unduhSertifikat')->table($withoutPosition))
            ->callAction(TestAction::make('unduhSertifikat')->table($withoutPosition), ['position' => ''])
            ->assertHasFormErrors(['position', 'end_date'])
            ->assertNoFileDownloaded();

        Livewire::test(ListInterns::class)
            ->callAction(TestAction::make('unduhSertifikat')->table($withoutPosition), [
                'position' => 'Web Developer',
                'end_date' => '2026-01-01',
            ])
            ->assertHasFormErrors(['end_date']);

        Livewire::test(ListInterns::class)
            ->callAction(TestAction::make('unduhSertifikat')->table($withoutPosition), [
                'position' => 'Web Developer',
                'end_date' => '2026-05-09',
            ])
            ->assertHasNoFormErrors()
            ->assertFileDownloaded('Sertifikat_Magang_Hamami_Hamzah.pdf');

        $this->assertSame('Web Developer', $withoutPosition->fresh()->position);
        $this->assertSame('2026-05-09', $withoutPosition->fresh()->end_date->toDateString());
    }
}
