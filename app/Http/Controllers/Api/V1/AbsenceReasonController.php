<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AbsenceReason;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The absence reasons list. Not per store: every store picks from the same
 * list, and only the head changes it. A reason is retired (`is_active` false),
 * never deleted, so absences recorded with it keep saying why.
 */
class AbsenceReasonController extends Controller
{
    /** Everything, retired reasons included; pickers show the active ones. */
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => AbsenceReason::query()->ordered()->get()->map(fn (AbsenceReason $reason) => $this->present($reason))->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', 'unique:absence_reasons,name'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        // Appended to the end of the picker unless an order is given.
        $validated['sort_order'] ??= ((int) AbsenceReason::query()->max('sort_order')) + 1;
        $validated['is_active'] ??= true;

        return response()->json(['data' => $this->present(AbsenceReason::query()->create($validated))], 201);
    }

    /** Rename, reorder or retire. POST, not PUT — house convention. */
    public function update(Request $request, int $reasonId): JsonResponse
    {
        $reason = AbsenceReason::query()->find($reasonId);

        if ($reason === null) {
            throw new NotFoundHttpException("Absence reason {$reasonId} not found.");
        }

        $reason->update($request->validate([
            'name' => ['sometimes', 'string', 'max:120', Rule::unique('absence_reasons', 'name')->ignore($reason->id)],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['sometimes', 'boolean'],
        ]));

        return response()->json(['data' => $this->present($reason->fresh())]);
    }

    private function present(AbsenceReason $reason): array
    {
        return [
            'id' => (string) $reason->id,
            'name' => $reason->name,
            'sort_order' => (int) $reason->sort_order,
            'is_active' => (bool) $reason->is_active,
        ];
    }
}
