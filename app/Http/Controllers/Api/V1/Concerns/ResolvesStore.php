<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\ShiftAssignment;
use App\Models\Store;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

trait ResolvesStore
{
    /**
     * Routes carry the store_number string ("03759-00001"), matching
     * HiringPizza — NOT the numeric pk that NATS events use.
     */
    protected function resolveStore(string $storeNumber): Store
    {
        $store = Store::query()->where('store_number', $storeNumber)->first();

        if ($store === null) {
            throw new NotFoundHttpException("Store {$storeNumber} not found.");
        }

        return $store;
    }

    /** An assignment, only if its shift belongs to this store. */
    protected function findAssignment(int $storeId, int $assignmentId): ShiftAssignment
    {
        $assignment = ShiftAssignment::query()
            ->with('shift')
            ->whereHas('shift', fn ($query) => $query->forStore($storeId))
            ->find($assignmentId);

        if ($assignment === null) {
            throw new NotFoundHttpException("Shift assignment {$assignmentId} not found.");
        }

        return $assignment;
    }
}
