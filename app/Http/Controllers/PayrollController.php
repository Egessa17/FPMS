<?php

namespace App\Http\Controllers;

use App\Exceptions\ShiftException;
use App\Http\Requests\PayrollRequest;
use App\Http\Resources\PayrollResource;
use App\Models\DirectorLoan;
use App\Models\PayrollRun;
use App\Models\StaffMember;
use App\Models\StaffPayProfile;
use App\Models\User;
use App\Services\CorrectionService;
use App\Services\PayrollService;
use App\Services\TreasuryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class PayrollController extends Controller
{
    public function __construct(private PayrollService $payroll, private TreasuryService $treasury) {}

    public function directors(PayrollRequest $request): JsonResponse
    {
        return response()->json(User::whereHas('role', fn ($query) => $query->where('name', 'director'))
            ->where('status', 'active')->orderBy('name')->paginate($request->integer('per_page', 25), ['id', 'name']));
    }

    public function profiles(PayrollRequest $request): JsonResponse
    {
        return response()->json(StaffPayProfile::with('staffMember')->orderBy('staff_member_id')->paginate($request->integer('per_page', 25)));
    }

    public function profile(PayrollRequest $request, int $staff): JsonResponse
    {
        StaffMember::findOrFail($staff);

        return response()->json(['data' => StaffPayProfile::where('staff_member_id', $staff)->firstOrFail()]);
    }

    public function saveProfile(PayrollRequest $request, int $staff): JsonResponse
    {
        return response()->json(['data' => $this->payroll->profile($request->user()->id, $staff, $request->validated())]);
    }

    public function rates(PayrollRequest $request): JsonResponse
    {
        $page = DB::table('payroll_rate_sets')->orderByDesc('effective_from')->orderByDesc('id')->paginate($request->integer('per_page', 25));
        $page->getCollection()->transform(function ($rate) {
            $rate->rules = json_decode($rate->rules, true);

            return $rate;
        });

        return response()->json($page);
    }

    public function index(PayrollRequest $request): AnonymousResourceCollection
    {
        return PayrollResource::collection(PayrollRun::when($request->has('status'), fn ($q) => $q->where('status', $request->validated('status')))->orderByDesc('month')->paginate($request->integer('per_page', 25)));
    }

    public function show(PayrollRequest $request, int $payroll): PayrollResource
    {
        return new PayrollResource(PayrollRun::findOrFail($payroll));
    }

    public function store(PayrollRequest $request): PayrollResource
    {
        return new PayrollResource($this->payroll->create($request->user()->id, $request->validated()));
    }

    public function line(PayrollRequest $request, int $payroll, int $staff): PayrollResource
    {
        return new PayrollResource($this->payroll->line($request->user()->id, $payroll, $staff, $request->validated(), $request->isMethod('DELETE')));
    }

    public function submit(PayrollRequest $request, int $payroll): PayrollResource
    {
        return new PayrollResource($this->payroll->submit($request->user()->id, $payroll, $request->validated()));
    }

    public function decide(PayrollRequest $request, int $payroll): PayrollResource
    {
        return new PayrollResource($this->payroll->decide($request->user()->id, $payroll, $request->validated()));
    }

    public function versions(PayrollRequest $request, int $payroll): JsonResponse
    {
        PayrollRun::findOrFail($payroll);

        return response()->json(['data' => DB::table('payroll_versions')->where('payroll_run_id', $payroll)->orderBy('revision')->get()->map(function ($row) {
            $row->snapshot = json_decode($row->snapshot, true);

            return $row;
        })]);
    }

    public function expenses(PayrollRequest $request): JsonResponse
    {
        return response()->json(DB::table('payroll_expenses')->when($request->has('month'), fn ($q) => $q->where('month', $request->validated('month').'-01'))
            ->orderByDesc('month')->paginate($request->integer('per_page', 25)));
    }

    public function payslip(PayrollRequest $request, int $payroll, int $staff): Response
    {
        return DB::transaction(function () use ($payroll, $staff) {
            $run = PayrollRun::whereKey($payroll)->sharedLock()->firstOrFail();
            if (! in_array($run->status, ['submitted', 'approved'], true)) {
                throw new ShiftException('PAYSLIP_UNAVAILABLE', 'Payslips are available for submitted review or approved payroll.');
            }
            $line = DB::table('payroll_lines')->where('payroll_run_id', $payroll)->where('staff_member_id', $staff)->firstOrFail();
            $snapshot = json_decode($line->snapshot, true);
            $rows = '';
            foreach (['monthly_salary' => 'Basic salary'] as $key => $label) {
                $rows .= '<tr><th>'.e($label).'</th><td>'.e($snapshot['profile'][$key]).'</td></tr>';
            }
            foreach (['allowance' => 'Daily allowances', 'gross' => 'Gross earnings', 'paye' => 'PAYE', 'employee_nssf' => 'Employee NSSF',
                'employer_nssf' => 'Employer NSSF (hospital cost)', 'advance_recovery' => 'Advance recovery', 'medical_deduction' => 'Medical deduction',
                'local_service_tax' => 'Local service tax', 'net_pay' => 'Net pay'] as $key => $label) {
                $rows .= '<tr><th>'.e($label).'</th><td>'.e($snapshot['calculation'][$key]).'</td></tr>';
            }
            $html = '<!doctype html><html lang="en"><meta charset="utf-8"><title>PMC payslip</title><style>body{font-family:Arial,Helvetica,sans-serif;margin:40px}table{border-collapse:collapse;width:100%;max-width:650px}th,td{padding:9px;border-bottom:1px solid #ddd;text-align:left}td{text-align:right}</style><body><h1>Palace Medical Centre</h1><h2>'.($run->status === 'approved' ? 'Approved payslip' : 'PREVIEW - awaiting approval').'</h2><p>Month: '.e(substr($run->month, 0, 7)).' | Currency: UGX</p><p>'.e($snapshot['staff']['name']).' | '.e($snapshot['staff']['department_name']).'</p><table>'.$rows.'</table><p>Payroll #'.$run->id.' | Revision '.$run->revision.'</p><p>Approval does not confirm payment. Payment receipts are recorded separately.</p></body></html>';

            return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="payslip-'.$payroll.'-'.$staff.'.html"',
                'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox"]);
        });
    }

    public function loans(PayrollRequest $request): JsonResponse
    {
        $page = DirectorLoan::orderByDesc('id')->paginate($request->integer('per_page', 25));
        $page->getCollection()->transform(fn ($loan) => $this->loanData($loan->id));

        return response()->json($page);
    }

    private function loanData(int $id): array
    {
        return DB::transaction(function () use ($id) {
            $loan = DirectorLoan::whereKey($id)->sharedLock()->firstOrFail();

            return $loan->toArray() + ['outstanding' => TreasuryService::loanBalance($loan),
                'entries' => DB::table('treasury_entries')->where('loan_id', $id)->orderBy('id')->pluck('id')->map(fn ($entry) => TreasuryService::receipt($entry))];
        });
    }

    public function loan(PayrollRequest $request, int $loan): JsonResponse
    {
        return response()->json(['data' => $this->loanData($loan)]);
    }

    public function createLoan(PayrollRequest $request): JsonResponse
    {
        $loan = $this->treasury->loan($request->user()->id, $request->validated());

        return response()->json(['data' => $this->loanData($loan->id)], 201);
    }

    public function decideLoan(PayrollRequest $request, int $loan): JsonResponse
    {
        $this->treasury->decideLoan($request->user()->id, $loan, $request->validated());

        return response()->json(['data' => $this->loanData($loan)]);
    }

    public function loanEntry(PayrollRequest $request, int $loan): JsonResponse
    {
        return response()->json(['data' => $this->treasury->entry($request->user()->id, $request->validated('kind'), $request->validated() + ['loan_id' => $loan])]);
    }

    public function advance(PayrollRequest $request, int $staff): JsonResponse
    {
        return response()->json(['data' => $this->treasury->entry($request->user()->id, 'advance_disbursed', $request->validated() + ['staff_member_id' => $staff])]);
    }

    public function advances(PayrollRequest $request, int $staff): JsonResponse
    {
        StaffMember::findOrFail($staff);

        return DB::transaction(function () use ($staff) {
            CorrectionService::lock();

            return response()->json(['data' => TreasuryService::advanceBalance($staff) + ['entries' => DB::table('treasury_entries')->where('kind', 'advance_disbursed')->where('staff_member_id', $staff)->pluck('id')->map(fn ($id) => TreasuryService::receipt($id))]]);
        });
    }

    public function pay(PayrollRequest $request, int $payroll): JsonResponse
    {
        return response()->json(['data' => $this->treasury->entry($request->user()->id, $request->validated('kind'), $request->validated() + ['payroll_run_id' => $payroll])]);
    }

    public function void(PayrollRequest $request, int $entry): JsonResponse
    {
        return response()->json(['data' => $this->treasury->void($request->user()->id, $entry, $request->validated())]);
    }
}
