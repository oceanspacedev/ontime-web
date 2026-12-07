<?php

namespace Tests\Feature;

use App\Filament\Exports\EmployeeExporter;
use App\Filament\Exports\FreelancerExporter;
use App\Filament\Exports\InternExporter;
use App\Filament\Imports\EmployeeImporter;
use App\Filament\Imports\FreelancerImporter;
use App\Filament\Imports\InternImporter;
use App\Filament\Resources\EmployeeResource\Pages\ListEmployees;
use App\Filament\Resources\FreelanceResource\Pages\ListFreelancers;
use App\Filament\Resources\InternResource\Pages\ListInterns;
use App\Models\LeaveRequest;
use App\Models\ShiftSwapRequest;
use App\Models\User;
use App\Notifications\ApprovalRequestedNotification;
use App\Notifications\ApprovalResolvedNotification;
use App\Notifications\AttendanceReminderNotification;
use App\Notifications\ShiftSwapUpdatedNotification;
use Filament\Actions\Exports\Models\Export;
use Filament\Actions\Imports\ImportDispatcher;
use Filament\Actions\Imports\Jobs\ImportCsv;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Horizon works three queues in this order: notifications, default, exports. Pushes go to the first and
 * the Filament imports and exports to the last, so a large export does not delay an attendance reminder.
 */
class QueueRoutingTest extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Storage::fake('local');
        Role::findOrCreate('Superadmin', 'web');

        $this->superadmin = User::factory()->create();
        $this->superadmin->assignRole('Superadmin');
    }

    public function test_horizon_listens_on_the_queues_the_jobs_are_sent_to(): void
    {
        $this->assertSame(['notifications', 'default', 'exports'], config('horizon.defaults.supervisor-1.queue'));
    }

    /**
     * @return array<string, array{0: callable(): Notification}>
     */
    public static function notifications(): array
    {
        return [
            'approval requested' => [fn (): Notification => new ApprovalRequestedNotification(new LeaveRequest, 'leave', 'Budi', 1)],
            'approval resolved' => [fn (): Notification => new ApprovalResolvedNotification(new LeaveRequest, 'leave', 'approved')],
            'attendance reminder' => [fn (): Notification => new AttendanceReminderNotification('Judul', 'Isi', ['kind' => 'check_in'])],
            'shift swap' => [fn (): Notification => new ShiftSwapUpdatedNotification(new ShiftSwapRequest, 'requested', 'Judul', 'Isi')],
        ];
    }

    /**
     * @param  callable(): Notification  $make
     */
    #[DataProvider('notifications')]
    public function test_every_push_is_sent_to_the_notifications_queue(callable $make): void
    {
        config(['services.onesignal.app_id' => 'app-id', 'services.onesignal.rest_api_key' => 'rest-key']);
        Queue::fake();

        $this->superadmin->notify($make());

        Queue::assertPushedOn('notifications', SendQueuedNotifications::class);
        $this->assertSame(['notifications'], $this->queuesUsed());
    }

    /**
     * @return array<string, array{0: class-string, 1: array<string, string>}>
     */
    public static function importers(): array
    {
        return [
            'employees' => [EmployeeImporter::class],
            'freelancers' => [FreelancerImporter::class],
            'interns' => [InternImporter::class],
        ];
    }

    /**
     * @param  class-string  $importer
     */
    #[DataProvider('importers')]
    public function test_every_import_is_sent_to_the_exports_queue(string $importer): void
    {
        Queue::fake();
        $this->actingAs($this->superadmin);

        $import = Import::create(['file_name' => 'data.csv', 'file_path' => 'data.csv', 'importer' => $importer, 'total_rows' => 1, 'user_id' => $this->superadmin->id]);

        app(ImportDispatcher::class)->dispatch($import, [[['Kolom' => 'nilai']]], [], [], ImportCsv::class, 'web');

        Queue::assertPushedOn('exports', ImportCsv::class);
        $this->assertSame(['exports'], $this->queuesUsed());
    }

    /**
     * @return array<string, array{0: class-string, 1: class-string}>
     */
    public static function exporters(): array
    {
        return [
            'employees' => [ListEmployees::class, EmployeeExporter::class],
            'freelancers' => [ListFreelancers::class, FreelancerExporter::class],
            'interns' => [ListInterns::class, InternExporter::class],
        ];
    }

    /**
     * @param  class-string  $page
     * @param  class-string  $exporter
     */
    #[DataProvider('exporters')]
    public function test_every_export_is_sent_to_the_exports_queue(string $page, string $exporter): void
    {
        Queue::fake();
        $this->actingAs($this->superadmin);

        Livewire::test($page)->callAction('exportSpreadsheet');

        $this->assertSame($exporter, Export::query()->firstOrFail()->exporter);
        $this->assertSame(['exports'], $this->queuesUsed());
    }

    /**
     * Every queue a job was pushed to, without duplicates. Null is the connection's default queue.
     *
     * @return list<string|null>
     */
    private function queuesUsed(): array
    {
        return collect(Queue::pushedJobs())
            ->flatten(1)
            ->map(fn (array $pushed): ?string => $pushed['queue'])
            ->unique()
            ->values()
            ->all();
    }
}
