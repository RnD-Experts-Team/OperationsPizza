<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ResolvesStore;
use App\Http\Controllers\Controller;
use App\Models\ActualShift;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** An employee's absences at this store, for the employee profile. */
class EmployeeAbsenceController extends Controller
{
    use ResolvesStore;

    /**
     * Newest first. Every absence the employee has at THIS store (what the
     * caller's store role covers), however it was recorded: a call-off, a no call
     * no show, or an old debrief imported later. No cap and no paging: one
     * person's absences are a short list.
     */
    public function index(Request $request, string $storeId, int $employeeId): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $store = $this->resolveStore($storeId);

        $employee = Employee::query()->assignedToStore((string) $store->store_number)->find($employeeId);

        if ($employee === null) {
            throw new NotFoundHttpException("Employee {$employeeId} is not assigned to store {$store->store_number}.");
        }

        $absences = ActualShift::query()
            ->with('absenceReason')
            ->where('store_id', $store->id)
            ->where('employee_id', $employee->id)
            ->where('review_state', ActualShift::REVIEW_ABSENT)
            ->when($validated['from'] ?? null, fn ($query, $from) => $query->whereDate('shift_date', '>=', $from))
            ->when($validated['to'] ?? null, fn ($query, $to) => $query->whereDate('shift_date', '<=', $to))
            ->orderByDesc('shift_date')
            ->orderByDesc('starts_at_utc')
            ->orderByDesc('id')
            ->get();

        $recorders = User::query()
            ->whereIn('id', $absences->pluck('reviewed_by_user_id')->filter()->unique()->all())
            ->pluck('name', 'id');

        return response()->json(['data' => $absences->map(fn (ActualShift $actual) => [
            'actual_shift_id' => (string) $actual->id,
            'assignment_id' => $actual->shift_assignment_id === null ? null : (string) $actual->shift_assignment_id,
            'shift_date' => $actual->shift_date?->toDateString(),
            'starts_at_utc' => $actual->starts_at_utc?->toIso8601String(),
            'ends_at_utc' => $actual->ends_at_utc?->toIso8601String(),
            'absence_reason' => $actual->absenceReason === null ? null : [
                'id' => (string) $actual->absenceReason->id,
                'name' => $actual->absenceReason->name,
            ],
            'called_off_at' => $actual->called_off_at?->toIso8601String(),
            'notice_minutes' => $actual->noticeMinutes(),
            'note' => $actual->manager_note,
            'imported_debrief_id' => $actual->imported_debrief_id,
            // Null for an imported debrief, which nobody on this system recorded.
            'recorded_by' => $actual->reviewed_by_user_id === null ? null : [
                'id' => (string) $actual->reviewed_by_user_id,
                'name' => $recorders[$actual->reviewed_by_user_id] ?? null,
            ],
        ])->values()->all()]);
    }
}
