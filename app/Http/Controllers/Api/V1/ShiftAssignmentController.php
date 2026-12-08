<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ResolvesStore;
use App\Http\Controllers\Controller;
use App\Services\Scheduling\ActualShiftService;
use App\Services\Scheduling\CallOffService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What happens to one employee's place on a shift: they call off, the call-off
 * is taken back, or somebody covers it. The assignment id is the card's id on
 * the week grid.
 */
class ShiftAssignmentController extends Controller
{
    use ResolvesStore;

    public function __construct(
        private readonly CallOffService $callOffs,
        private readonly ActualShiftService $actuals,
    ) {
    }

    public function callOff(Request $request, string $storeId, int $assignmentId): JsonResponse
    {
        $validated = $request->validate([
            'absence_reason_id' => ['required', 'integer', Rule::exists('absence_reasons', 'id')->where('is_active', true)],
            'note' => ['nullable', 'string', 'max:2000'],
            // When they told us; now if left out.
            'called_off_at' => ['nullable', 'date'],
        ]);

        $store = $this->resolveStore($storeId);
        $assignment = $this->findAssignment((int) $store->id, $assignmentId);

        $actual = $this->callOffs->callOff(
            $store,
            $assignment,
            (int) $validated['absence_reason_id'],
            $validated['note'] ?? null,
            isset($validated['called_off_at']) ? CarbonImmutable::parse($validated['called_off_at'])->utc() : null,
            $request->user()?->id,
        );

        return response()->json(['data' => [
            'assignment' => $this->callOffs->present($store, $assignment),
            'actual_shift' => $this->actuals->present($actual),
        ]]);
    }

    /** Undo a mistaken call-off. Refused once a cover exists. */
    public function undoCallOff(string $storeId, int $assignmentId): JsonResponse
    {
        $store = $this->resolveStore($storeId);
        $assignment = $this->findAssignment((int) $store->id, $assignmentId);

        $this->callOffs->undoCallOff($store, $assignment);

        return response()->json(['data' => ['assignment' => $this->callOffs->present($store, $assignment)]]);
    }

    public function cover(Request $request, string $storeId, int $assignmentId): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'],
            // Same as saving a shift: the manager has seen the warning and goes ahead.
            'force' => ['sometimes', 'boolean'],
        ]);

        $store = $this->resolveStore($storeId);
        $assignment = $this->findAssignment((int) $store->id, $assignmentId);

        $cover = $this->callOffs->cover(
            $store,
            $assignment,
            (int) $validated['employee_id'],
            $request->boolean('force'),
            $request,
        );

        return response()->json(['data' => [
            'assignment' => $this->callOffs->present($store, $cover),
            'covers' => $this->callOffs->present($store, $assignment),
        ]], 201);
    }
}
