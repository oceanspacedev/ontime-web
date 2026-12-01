<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\ResignationResource;
use App\Models\Resignation;
use App\Services\ApprovalFlowService;
use App\Services\WorkerAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ResignationApiController extends Controller
{
    /**
     * The user's own resignations and those in their data access, for anyone who files them
     * ("Create:Resignation") or follows them ("ViewAny:Resignation").
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        // Without either permission there is nothing to list (an intern or freelancer): an empty page, as before.
        if (! $user->can('ViewAny:Resignation') && ! $user->can('Create:Resignation')) {
            return response()->json(['data' => [], 'pagination' => ['current_page' => 1, 'last_page' => 1, 'total' => 0]]);
        }

        $resignations = Resignation::with(Resignation::workerEagerLoads())
            ->visibleTo($user)
            ->latest()
            ->paginate(15);

        return response()->json([
            'data' => ResignationResource::collection($resignations),
            'pagination' => [
                'current_page' => $resignations->currentPage(),
                'last_page' => $resignations->lastPage(),
                'total' => $resignations->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $employee = $request->user()->employee;
        if (! $employee) {
            return response()->json(['message' => 'Profil Karyawan tidak ditemukan.'], 422);
        }

        abort_unless($request->user()->can('Create:Resignation'), 403, 'Anda tidak memiliki akses untuk mengajukan pengunduran diri.');

        if (app(WorkerAccountService::class)->hasOpenResignation($employee)) {
            return response()->json(['message' => 'Anda sudah memiliki pengajuan pengunduran diri yang sedang diproses atau telah disetujui.'], 422);
        }

        $validated = $request->validate([
            'resignation_date' => 'required|date',
            'last_working_day' => 'required|date|after_or_equal:resignation_date',
            'reason' => 'required|string',
            'handover_notes' => 'nullable|string',
        ]);

        // Saved together with its approval steps, so a missing approval flow leaves nothing behind.
        $resignation = DB::transaction(function () use ($employee, $validated): Resignation {
            $resignation = Resignation::create([
                'employee_id' => $employee->id,
                'resignation_date' => $validated['resignation_date'],
                'last_working_day' => $validated['last_working_day'],
                'reason' => $validated['reason'],
                'handover_notes' => $validated['handover_notes'] ?? null,
                'status' => 'pending',
            ]);

            app(ApprovalFlowService::class)->generateSteps($resignation, 'resignation');

            return $resignation;
        });

        return response()->json([
            'message' => 'Pengajuan pengunduran diri berhasil dibuat.',
            'data' => new ResignationResource($resignation),
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $resignation = Resignation::with(Resignation::workerEagerLoads())->find($id);

        if (! $resignation) {
            return response()->json(['message' => 'Pengajuan pengunduran diri tidak ditemukan.'], 404);
        }

        if (! ApprovalApiController::canOpen($resignation, $request->user())) {
            return response()->json(['message' => 'Anda tidak memiliki akses ke pengajuan ini.'], 403);
        }

        return response()->json([
            'data' => new ResignationResource($resignation),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $employee = $request->user()->employee;
        if (! $employee) {
            return response()->json(['message' => 'Profil Karyawan tidak ditemukan.'], 422);
        }

        abort_unless($request->user()->can('Create:Resignation'), 403, 'Anda tidak memiliki akses untuk mengajukan pengunduran diri.');

        $resignation = Resignation::where('employee_id', $employee->id)->find($id);

        if (! $resignation) {
            return response()->json(['message' => 'Pengajuan pengunduran diri tidak ditemukan.'], 404);
        }

        if ($resignation->status !== 'pending') {
            return response()->json(['message' => 'Pengajuan yang sudah diproses tidak dapat diubah.'], 422);
        }

        if (! ApprovalFlowService::isUntouchedByApprovers($resignation)) {
            return response()->json(['message' => 'Pengajuan sudah mulai diproses, tidak bisa diubah.'], 422);
        }

        $validated = $request->validate([
            'resignation_date' => 'sometimes|date',
            'last_working_day' => 'sometimes|date|after_or_equal:resignation_date',
            'reason' => 'sometimes|string',
            'handover_notes' => 'nullable|string',
        ]);

        // Re-checked under a row lock: an approver may have acted while the form was being filled in.
        $updated = DB::transaction(function () use ($resignation, $validated): bool {
            $locked = Resignation::query()->lockForUpdate()->find($resignation->getKey());

            if (! $locked || ! ApprovalFlowService::isUntouchedByApprovers($locked)) {
                return false;
            }

            $resignation->update($validated);

            return true;
        });

        if (! $updated) {
            return response()->json(['message' => 'Pengajuan sudah mulai diproses, tidak bisa diubah.'], 422);
        }

        return response()->json([
            'message' => 'Pengajuan pengunduran diri berhasil diperbarui.',
            'data' => new ResignationResource($resignation),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $employee = $request->user()->employee;
        if (! $employee) {
            return response()->json(['message' => 'Profil Karyawan tidak ditemukan.'], 422);
        }

        abort_unless($request->user()->can('Create:Resignation'), 403, 'Anda tidak memiliki akses untuk mengajukan pengunduran diri.');

        $resignation = Resignation::where('employee_id', $employee->id)->find($id);

        if (! $resignation) {
            return response()->json(['message' => 'Pengajuan pengunduran diri tidak ditemukan.'], 404);
        }

        if ($resignation->status !== 'pending') {
            return response()->json(['message' => 'Pengajuan yang sudah diproses tidak dapat dibatalkan.'], 422);
        }

        if (! ApprovalFlowService::isUntouchedByApprovers($resignation)) {
            return response()->json(['message' => 'Pengajuan sudah mulai diproses, tidak bisa dibatalkan.'], 422);
        }

        // Re-checked under a row lock: an approver may have acted in the meantime.
        $cancelled = DB::transaction(function () use ($resignation): bool {
            $locked = Resignation::query()->lockForUpdate()->find($resignation->getKey());

            if (! $locked || ! ApprovalFlowService::isUntouchedByApprovers($locked)) {
                return false;
            }

            $locked->approvalSteps()->delete();
            $locked->delete();

            return true;
        });

        if (! $cancelled) {
            return response()->json(['message' => 'Pengajuan sudah mulai diproses, tidak bisa dibatalkan.'], 422);
        }

        return response()->json([
            'message' => 'Pengajuan pengunduran diri berhasil dibatalkan.',
        ]);
    }
}
