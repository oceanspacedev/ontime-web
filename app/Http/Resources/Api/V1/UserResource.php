<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Company;
use App\Services\AnnualLeaveService;
use App\Services\ApprovalFlowService;
use App\Services\ClientAdminGate;
use App\Services\GeofenceService;
use App\Support\StorageUrl;
use App\Support\WasteReport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $profile = $this->employee ?? $this->intern ?? $this->freelancer;
        $annualLeave = app(AnnualLeaveService::class);
        $masterFacePhoto = $profile?->master_face_photo ? $this->formatStorageUrl($profile->master_face_photo) : null;
        $masterFaceVerifiedAt = $profile?->master_face_verified_at?->toISOString();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'master_face_photo' => $masterFacePhoto,
            'master_face_verified_at' => $masterFaceVerifiedAt,
            'roles' => $this->getRoleNames(),
            'permissions' => $this->getAllPermissions()->pluck('name')->values(),
            'access' => [
                // The Tim tab: schedules ("ViewAny:ShiftSchedule") for workers inside the data access.
                'can_manage_team' => $this->resource->can('ViewAny:ShiftSchedule') && $this->resource->canManageWorkers(),
                // The store coordinator's app: one approval settles every stage ("ApproveAllStages:Approval").
                'is_coordinator' => ApprovalFlowService::closesAllStages($this->resource),
                'waste_url' => WasteReport::urlFor($this->resource),
                'client_admin' => collect(ClientAdminGate::permissions($this->resource))->only(['is_pic', 'can_manage_companies', 'can_manage_accounts'])->all(),
            ],
            'employee' => $this->employee ? [
                'id' => $this->employee->id,
                'nip' => $this->employee->nip,
                'full_name' => $this->employee->full_name,
                'master_face_photo' => $this->formatStorageUrl($this->employee->master_face_photo),
                'master_face_verified_at' => $this->employee->master_face_verified_at?->toISOString(),
                'company' => $this->formatCompany($this->employee->company),
                'division' => $this->employee->division ? [
                    'id' => $this->employee->division->id,
                    'name' => $this->employee->division->name,
                ] : null,
                'job_title' => $this->employee->jobTitle ? [
                    'id' => $this->employee->jobTitle->id,
                    'name' => $this->employee->jobTitle->name,
                ] : null,
                'job_level' => $this->employee->jobLevel ? [
                    'id' => $this->employee->jobLevel->id,
                    'name' => $this->employee->jobLevel->name,
                ] : null,
                'has_annual_leave' => $annualLeave->isEligible($this->employee),
                'annual_leave_quota' => $annualLeave->quota($this->employee),
            ] : null,
            'intern' => $this->intern ? [
                'id' => $this->intern->id,
                'full_name' => $this->intern->full_name,
                'institution' => $this->intern->institution ?? $this->intern->school ?? 'Universitas/Instansi',
                'master_face_photo' => $this->formatStorageUrl($this->intern->master_face_photo),
                'master_face_verified_at' => $this->intern->master_face_verified_at?->toISOString(),
                'company' => $this->formatCompany($this->intern->company),
                'division' => $this->intern->division ? [
                    'id' => $this->intern->division->id,
                    'name' => $this->intern->division->name,
                ] : null,
                'mentor' => $this->intern->mentor ? [
                    'id' => $this->intern->mentor->id,
                    'full_name' => $this->intern->mentor->full_name ?? $this->intern->mentor->name ?? 'Mentor Terhubung',
                ] : null,
            ] : null,
            'freelancer' => $this->freelancer ? [
                'id' => $this->freelancer->id,
                'full_name' => $this->freelancer->full_name,
                'institution' => filled($this->freelancer->institution) ? $this->freelancer->institution : null,
                'master_face_photo' => $this->formatStorageUrl($this->freelancer->master_face_photo),
                'master_face_verified_at' => $this->freelancer->master_face_verified_at?->toISOString(),
                'company' => $this->formatCompany($this->freelancer->company),
                'division' => $this->freelancer->division ? [
                    'id' => $this->freelancer->division->id,
                    'name' => $this->freelancer->division->name,
                ] : null,
                'supervisor' => $this->freelancer->supervisor ? [
                    'id' => $this->freelancer->supervisor->id,
                    'full_name' => $this->freelancer->supervisor->full_name ?? $this->freelancer->supervisor->name ?? 'Supervisor PIC',
                ] : null,
            ] : null,
        ];
    }

    private function formatStorageUrl(?string $path): ?string
    {
        return StorageUrl::for($path);
    }

    private function formatCompany(?Company $company): ?array
    {
        if (! $company) {
            return null;
        }

        return [
            'id' => $company->id,
            'name' => $company->name,
            'latitude' => $company->latitude ? (float) $company->latitude : null,
            'longitude' => $company->longitude ? (float) $company->longitude : null,
            // Only the locations the server's geofence accepts, each with the radius it checks against.
            'locations' => $company->locations ? $company->locations->where('is_active', true)->values()->map(fn ($loc) => [
                'id' => $loc->id,
                'name' => $loc->name,
                'latitude' => (float) $loc->latitude,
                'longitude' => (float) $loc->longitude,
                'radius_meters' => GeofenceService::resolveRadius($loc->radius_meters, $company->policy?->geofence_radius_meters),
            ]) : [],
            // Radius of the head office coordinates above.
            'geofence_radius_meters' => GeofenceService::resolveRadius(null, $company->policy?->geofence_radius_meters),
            'policy' => $company->policy ? [
                'require_gps' => (bool) $company->policy->require_gps,
                'require_photo' => (bool) $company->policy->require_photo,
                'require_face_recognition' => (bool) $company->policy->require_face_recognition,
                'require_liveness' => (bool) $company->policy->require_liveness,
                'selfie_mode' => $company->policy->selfieMode(),
                'mock_location_action' => $company->policy->mock_location_action ?? 'reject',
                'face_match_threshold' => (int) ($company->policy->face_match_threshold ?? 60),
                'face_fail_action' => $company->policy->face_fail_action ?? 'reject',
                'mode_label' => $company->policy->modeLabel(),
                'late_tolerance_minutes' => (int) $company->policy->late_tolerance_minutes,
                'work_start_time' => $company->policy->work_start_time,
                'work_end_time' => $company->policy->work_end_time,
            ] : null,
        ];
    }
}
