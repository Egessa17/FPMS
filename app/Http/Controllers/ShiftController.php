<?php

namespace App\Http\Controllers;

use App\Http\Requests\ShiftRequest;
use App\Http\Resources\FinancialOpeningResource;
use App\Http\Resources\ShiftResource;
use App\Models\FinancialOpening;
use App\Models\Shift;
use App\Services\ShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class ShiftController extends Controller
{
    public function __construct(private ShiftService $service) {}

    public function openings(ShiftRequest $request): AnonymousResourceCollection
    {
        return FinancialOpeningResource::collection(FinancialOpening::orderByDesc('id')->paginate($request->integer('per_page', 25)));
    }

    public function submitOpening(ShiftRequest $request): FinancialOpeningResource
    {
        return new FinancialOpeningResource($this->service->submitOpening($request->user()->id, $request->validated()));
    }

    public function decideOpening(ShiftRequest $request, int $opening): FinancialOpeningResource
    {
        return new FinancialOpeningResource($this->service->decideOpening($request->user()->id, $opening, $request->validated()));
    }

    public function index(ShiftRequest $request): JsonResponse
    {
        $query = Shift::query();
        foreach (['status', 'business_date'] as $field) {
            if ($request->has($field)) {
                $query->where($field, $request->validated($field));
            }
        }

        return response()->json($query->orderByDesc('order_key')->paginate($request->integer('per_page', 25),
            ['id', 'business_date', 'period', 'status', 'version', 'closed_at']));
    }

    public function notices(ShiftRequest $request): JsonResponse
    {
        return response()->json(DB::table('shift_notices')->where('user_id', $request->user()->id)->orderByDesc('id')
            ->paginate($request->integer('per_page', 25), ['id', 'shift_id', 'created_at']));
    }

    public function show(int $shift): ShiftResource
    {
        return new ShiftResource(Shift::findOrFail($shift));
    }

    public function store(ShiftRequest $request): ShiftResource
    {
        return new ShiftResource($this->service->open($request->user()->id, $request->validated()));
    }

    public function line(ShiftRequest $request, int $shift, ?int $line = null): ShiftResource
    {
        return new ShiftResource($this->service->line($request->user()->id, $shift, $request->validated(), $line));
    }

    public function roster(ShiftRequest $request, int $shift): ShiftResource
    {
        return new ShiftResource($this->service->roster($request->user()->id, $shift, $request->validated()));
    }

    public function movement(ShiftRequest $request, int $shift): ShiftResource
    {
        return new ShiftResource($this->service->movement($request->user()->id, $shift, $request->validated()));
    }

    public function removeLine(ShiftRequest $request, int $shift, int $line): ShiftResource
    {
        return new ShiftResource($this->service->remove($request->user()->id, $shift, $line, 'shift_lines', $request->validated()));
    }

    public function removeMovement(ShiftRequest $request, int $shift, int $movement): ShiftResource
    {
        return new ShiftResource($this->service->remove($request->user()->id, $shift, $movement, 'shift_movements', $request->validated()));
    }

    public function reconcile(ShiftRequest $request, int $shift): ShiftResource
    {
        return new ShiftResource($this->service->reconcile($request->user()->id, $shift, $request->validated()));
    }

    public function close(ShiftRequest $request, int $shift): ShiftResource
    {
        return new ShiftResource($this->service->close($request->user()->id, $shift, $request->validated()));
    }
}
