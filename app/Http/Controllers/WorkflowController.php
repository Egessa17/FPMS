<?php

namespace App\Http\Controllers;

use App\Http\Requests\WorkflowRequest;
use App\Http\Resources\RequisitionResource;
use App\Http\Resources\ShiftResource;
use App\Http\Resources\SupplierInvoiceResource;
use App\Http\Resources\UnlockRequestResource;
use App\Models\Requisition;
use App\Models\Shift;
use App\Models\SupplierInvoice;
use App\Models\UnlockRequest;
use App\Services\CorrectionService;
use App\Services\PurchasingService;
use App\Services\ShiftTotals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class WorkflowController extends Controller
{
    public function __construct(private CorrectionService $corrections, private PurchasingService $purchasing) {}

    public function unlocks(WorkflowRequest $request): AnonymousResourceCollection
    {
        return UnlockRequestResource::collection(UnlockRequest::when($request->has('status'), fn ($q) => $q->where('status', $request->validated('status')))->orderByDesc('id')->paginate($request->integer('per_page', 25)));
    }

    public function unlock(WorkflowRequest $request, int $unlock): UnlockRequestResource
    {
        return new UnlockRequestResource(UnlockRequest::findOrFail($unlock));
    }

    public function requestUnlock(WorkflowRequest $request, int $shift): UnlockRequestResource
    {
        return new UnlockRequestResource($this->corrections->request($request->user()->id, $shift, $request->validated()));
    }

    public function decideUnlock(WorkflowRequest $request, int $unlock): UnlockRequestResource
    {
        return new UnlockRequestResource($this->corrections->decide($request->user()->id, $unlock, $request->validated()));
    }

    public function review(WorkflowRequest $request, int $shift): ShiftResource
    {
        return new ShiftResource($this->corrections->review($request->user()->id, $shift, $request->validated()));
    }

    public function revisions(WorkflowRequest $request, int $shift): JsonResponse
    {
        Shift::findOrFail($shift);

        return response()->json(DB::table('shift_revisions')->where('shift_id', $shift)->orderByDesc('revision')
            ->paginate($request->integer('per_page', 25), ['id', 'revision', 'source_shift_id', 'created_by', 'reason', 'created_at']));
    }

    public function revision(WorkflowRequest $request, int $shift, int $revision): JsonResponse
    {
        $row = DB::table('shift_revisions')->where('shift_id', $shift)->where('revision', $revision)->firstOrFail();

        return response()->json(['data' => array_replace((array) $row, ['snapshot' => json_decode($row->snapshot, true)])]);
    }

    public function requisitions(WorkflowRequest $request): AnonymousResourceCollection
    {
        return RequisitionResource::collection(Requisition::when($request->has('status'), fn ($q) => $q->where('status', $request->validated('status')))->orderByDesc('id')->paginate($request->integer('per_page', 25)));
    }

    public function requisition(WorkflowRequest $request, int $requisition): RequisitionResource
    {
        return new RequisitionResource(Requisition::findOrFail($requisition));
    }

    public function submit(WorkflowRequest $request): RequisitionResource
    {
        return new RequisitionResource($this->purchasing->submit($request->user()->id, $request->validated()));
    }

    public function decide(WorkflowRequest $request, int $requisition): RequisitionResource
    {
        return new RequisitionResource($this->purchasing->decide($request->user()->id, $requisition, $request->validated()));
    }

    public function pay(WorkflowRequest $request, int $requisition): JsonResponse
    {
        return response()->json(['data' => $this->purchasing->pay($request->user()->id, $requisition, $request->validated())]);
    }

    public function void(WorkflowRequest $request, int $requisition, int $payment): JsonResponse
    {
        return response()->json(['data' => $this->purchasing->void($request->user()->id, $requisition, $payment, $request->validated())]);
    }

    public function invoices(WorkflowRequest $request): AnonymousResourceCollection
    {
        return SupplierInvoiceResource::collection(SupplierInvoice::orderByDesc('id')->paginate($request->integer('per_page', 25)));
    }

    public function invoice(WorkflowRequest $request, int $invoice): SupplierInvoiceResource
    {
        return new SupplierInvoiceResource(SupplierInvoice::findOrFail($invoice));
    }

    public function saveInvoice(WorkflowRequest $request, ?int $invoice = null): SupplierInvoiceResource
    {
        return new SupplierInvoiceResource($this->purchasing->invoice($request->user()->id, $request->validated(), $invoice));
    }

    public function attach(WorkflowRequest $request, int $invoice): SupplierInvoiceResource
    {
        return new SupplierInvoiceResource($this->purchasing->attach($request->user()->id, $invoice, $request->validated(), $request->file('file')));
    }

    public function download(WorkflowRequest $request, int $invoice, int $attachment): Response
    {
        $row = DB::table('invoice_attachments')->where('invoice_id', $invoice)->where('id', $attachment)->firstOrFail();
        $bytes = Crypt::decryptString(Storage::disk('invoices')->get($row->path));
        $extension = match ($row->mime) {
            'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', default => 'png'
        };

        return response($bytes, 200, ['Content-Type' => $row->mime,
            'Content-Disposition' => 'attachment; filename="invoice-attachment-'.$attachment.'.'.$extension.'"',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "sandbox; default-src 'none'"]);
    }

    public function notices(WorkflowRequest $request): JsonResponse
    {
        return response()->json(DB::table('workflow_notices')->where('user_id', $request->user()->id)->orderByDesc('id')
            ->paginate($request->integer('per_page', 25), ['id', 'kind', 'record_id', 'created_at']));
    }

    public function summary(WorkflowRequest $request): JsonResponse
    {
        $start = Carbon::createFromFormat('!Y-m-d', $request->validated('date'), 'Africa/Kampala');
        $rows = Requisition::where('decided_at', '>=', $start->copy()->utc())->where('decided_at', '<', $start->copy()->addDay()->utc())
            ->orderBy('id')->get();
        $result = ['date' => $start->toDateString(), 'timezone' => 'Africa/Kampala'];
        foreach (['approved', 'rejected'] as $status) {
            $items = $rows->where('status', $status);
            $result[$status] = ['count' => $items->count(),
                'amount' => $items->reduce(fn ($sum, $record) => ShiftTotals::add($sum, $record->amount), '0.00'),
                'requisition_ids' => $items->pluck('id')->values()];
        }

        return response()->json(['data' => $result]);
    }
}
