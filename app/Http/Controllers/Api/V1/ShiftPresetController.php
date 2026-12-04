<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ResolvesStore;
use App\Http\Controllers\Controller;
use App\Models\StoreShiftPreset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ShiftPresetController extends Controller
{
    use ResolvesStore;

    public function index(string $storeId): JsonResponse
    {
        $store = $this->resolveStore($storeId);

        $presets = StoreShiftPreset::query()
            ->where('store_id', $store->id)
            ->orderBy('start_time')
            ->orderBy('label')
            ->get();

        return response()->json(['data' => $presets->map(fn (StoreShiftPreset $preset) => $this->present($preset))->all()]);
    }

    /** Upsert by label: saving an existing label replaces its times (that is how a preset is edited). */
    public function store(Request $request, string $storeId): JsonResponse
    {
        $store = $this->resolveStore($storeId);

        $validated = $request->validate([
            'label' => ['required', 'string', 'max:60'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'different:start_time'],
        ]);

        $preset = StoreShiftPreset::query()->firstOrNew([
            'store_id' => $store->id,
            'label' => $validated['label'],
        ]);
        $created = ! $preset->exists;

        $preset->fill([
            'start_time' => $validated['start_time'],
            'end_time' => $validated['end_time'],
        ])->save();

        return response()->json(['data' => $this->present($preset)], $created ? 201 : 200);
    }

    public function destroy(string $storeId, int $presetId): JsonResponse
    {
        $store = $this->resolveStore($storeId);

        $preset = StoreShiftPreset::query()->where('store_id', $store->id)->find($presetId);

        if ($preset === null) {
            throw new NotFoundHttpException("Shift preset {$presetId} not found.");
        }

        $preset->delete();

        return response()->json(null, 204);
    }

    private function present(StoreShiftPreset $preset): array
    {
        return [
            'id' => $preset->id,
            'label' => $preset->label,
            'start_time' => substr((string) $preset->start_time, 0, 5),
            'end_time' => substr((string) $preset->end_time, 0, 5),
        ];
    }
}
