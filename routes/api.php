<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\OperationsController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\UserAccessController;
use App\Http\Controllers\WorkflowController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->middleware('throttle:60,1');
Route::prefix('auth')->middleware('throttle:access')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->name('access.login');
    Route::post('/setup', [AuthController::class, 'setup'])->name('access.setup');
    Route::post('/otp/verify', [AuthController::class, 'verify'])->name('access.verify');
    Route::post('/otp/resend', [AuthController::class, 'resend'])->name('access.resend');
    Route::post('/password/reset', [AuthController::class, 'reset'])->name('access.reset');
});
Route::middleware(['auth:sanctum', 'account.active', 'throttle:60,1'])->group(function () {
    Route::get('/opening-balances', [ShiftController::class, 'openings'])->middleware('can:openings.view')->name('openings.index');
    Route::post('/opening-balances', [ShiftController::class, 'submitOpening'])->middleware('can:openings.manage')->name('openings.store');
    Route::post('/opening-balances/{opening}/decision', [ShiftController::class, 'decideOpening'])->whereNumber('opening')->middleware('can:openings.decide')->name('openings.decide');
    Route::get('/shift-notices', [ShiftController::class, 'notices'])->middleware('can:shifts.notices')->name('shifts.notices');
    Route::middleware('can:shifts.view')->group(function () {
        Route::get('/shifts', [ShiftController::class, 'index'])->name('shifts.index');
        Route::get('/shifts/{shift}', [ShiftController::class, 'show'])->whereNumber('shift');
    });
    Route::middleware('can:shifts.manage')->group(function () {
        Route::post('/shifts', [ShiftController::class, 'store'])->name('shifts.store');
        Route::put('/shifts/{shift}/roster', [ShiftController::class, 'roster'])->whereNumber('shift')->name('shifts.roster');
        Route::post('/shifts/{shift}/lines', [ShiftController::class, 'line'])->whereNumber('shift')->name('shifts.lines.store');
        Route::patch('/shifts/{shift}/lines/{line}', [ShiftController::class, 'line'])->whereNumber(['shift', 'line'])->name('shifts.lines.update');
        Route::delete('/shifts/{shift}/lines/{line}', [ShiftController::class, 'removeLine'])->whereNumber(['shift', 'line'])->name('shifts.lines.destroy');
        Route::post('/shifts/{shift}/movements', [ShiftController::class, 'movement'])->whereNumber('shift')->name('shifts.movements.store');
        Route::delete('/shifts/{shift}/movements/{movement}', [ShiftController::class, 'removeMovement'])->whereNumber(['shift', 'movement'])->name('shifts.movements.destroy');
        Route::put('/shifts/{shift}/reconciliation', [ShiftController::class, 'reconcile'])->whereNumber('shift')->name('shifts.reconcile');
        Route::post('/shifts/{shift}/close', [ShiftController::class, 'close'])->whereNumber('shift')->name('shifts.close');
    });
    Route::middleware('can:setup.view')->group(function () {
        Route::get('/departments', [SetupController::class, 'departments'])->name('departments.index');
        Route::get('/departments/{department}', [SetupController::class, 'department'])->whereNumber('department');
        Route::get('/services', [SetupController::class, 'services'])->name('services.index');
        Route::get('/services/{service}', [SetupController::class, 'service'])->whereNumber('service');
        Route::get('/services/{service}/prices', [SetupController::class, 'prices'])->whereNumber('service')->name('services.prices.index');
    });
    Route::middleware('can:setup.manage')->group(function () {
        Route::post('/departments', [SetupController::class, 'createDepartment'])->name('departments.store');
        Route::patch('/departments/{department}', [SetupController::class, 'updateDepartment'])->whereNumber('department')->name('departments.update');
        Route::post('/departments/{department}/deactivate', [SetupController::class, 'departmentStatus'])->whereNumber('department')->name('departments.deactivate');
        Route::post('/departments/{department}/reactivate', [SetupController::class, 'departmentStatus'])->whereNumber('department')->name('departments.reactivate');
        Route::post('/services', [SetupController::class, 'createService'])->name('services.store');
        Route::patch('/services/{service}', [SetupController::class, 'updateService'])->whereNumber('service')->name('services.update');
        Route::post('/services/{service}/prices', [SetupController::class, 'changePrice'])->whereNumber('service')->name('services.prices.store');
        Route::post('/services/{service}/deactivate', [SetupController::class, 'serviceStatus'])->whereNumber('service')->name('services.deactivate');
        Route::post('/services/{service}/reactivate', [SetupController::class, 'serviceStatus'])->whereNumber('service')->name('services.reactivate');
    });
    Route::middleware('can:staff.view')->group(function () {
        Route::get('/staff', [SetupController::class, 'staffMembers'])->name('staff.index');
        Route::get('/staff/{staff}', [SetupController::class, 'staffMember'])->whereNumber('staff');
    });
    Route::middleware('can:staff.manage')->group(function () {
        Route::post('/staff', [SetupController::class, 'createStaff'])->name('staff.store');
        Route::patch('/staff/{staff}', [SetupController::class, 'updateStaff'])->whereNumber('staff')->name('staff.update');
        Route::post('/staff/{staff}/deactivate', [SetupController::class, 'staffStatus'])->whereNumber('staff')->name('staff.deactivate');
        Route::post('/staff/{staff}/reactivate', [SetupController::class, 'staffStatus'])->whereNumber('staff')->name('staff.reactivate');
    });
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::middleware('can:users.manage')->prefix('users')->group(function () {
        Route::get('/', [UserAccessController::class, 'index']);
        Route::post('/', [UserAccessController::class, 'store'])->name('users.store');
        Route::get('/{user}', [UserAccessController::class, 'show'])->whereNumber('user');
        Route::get('/{user}/sessions', [UserAccessController::class, 'sessions'])->whereNumber('user');
        Route::post('/{user}/regenerate-password', [UserAccessController::class, 'regenerate'])->whereNumber('user')->name('users.regenerate');
        Route::post('/{user}/suspend', [UserAccessController::class, 'suspend'])->whereNumber('user')->name('users.suspend');
        Route::post('/{user}/reactivate', [UserAccessController::class, 'reactivate'])->whereNumber('user')->name('users.reactivate');
        Route::post('/{user}/email-change-requests', [UserAccessController::class, 'requestEmail'])->whereNumber('user')->name('users.email.request');
    });
    Route::get('/email-change-requests', [UserAccessController::class, 'emailRequests'])->middleware('can:users.email.view');
    Route::post('/email-change-requests/{change}/decision', [UserAccessController::class, 'decideEmail'])
        ->whereNumber('change')->middleware('can:users.email.decide')->name('users.email.decide');
});

Route::middleware(['auth:sanctum', 'account.active', 'throttle:60,1'])->controller(WorkflowController::class)->group(function () {
    Route::get('/unlock-requests', 'unlocks')->middleware('can:unlock.view')->name('unlocks.index');
    Route::get('/unlock-requests/{unlock}', 'unlock')->whereNumber('unlock')->middleware('can:unlock.view')->name('unlocks.show');
    Route::post('/shifts/{shift}/unlock-requests', 'requestUnlock')->whereNumber('shift')->middleware('can:unlock.request')->name('unlocks.store');
    Route::post('/unlock-requests/{unlock}/decision', 'decideUnlock')->whereNumber('unlock')->middleware('can:unlock.decide')->name('unlocks.decide');
    Route::post('/shifts/{shift}/review', 'review')->whereNumber('shift')->middleware('can:shifts.manage')->name('shifts.review');
    Route::get('/shifts/{shift}/revisions', 'revisions')->whereNumber('shift')->middleware('can:shifts.view')->name('shifts.revisions');
    Route::get('/shifts/{shift}/revisions/{revision}', 'revision')->whereNumber(['shift', 'revision'])->middleware('can:shifts.view')->name('shifts.revision');
    Route::get('/requisitions/decision-summary', 'summary')->middleware('can:requisitions.view')->name('requisitions.summary');
    Route::get('/requisitions', 'requisitions')->middleware('can:requisitions.view')->name('requisitions.index');
    Route::get('/requisitions/{requisition}', 'requisition')->whereNumber('requisition')->middleware('can:requisitions.view')->name('requisitions.show');
    Route::post('/requisitions', 'submit')->middleware('can:requisitions.manage')->name('requisitions.store');
    Route::post('/requisitions/{requisition}/decision', 'decide')->whereNumber('requisition')->middleware('can:requisitions.decide')->name('requisitions.decide');
    Route::post('/requisitions/{requisition}/payments', 'pay')->whereNumber('requisition')->middleware('can:requisitions.manage')->name('requisitions.pay');
    Route::post('/requisitions/{requisition}/payments/{payment}/void', 'void')->whereNumber(['requisition', 'payment'])->middleware('can:requisitions.manage')->name('payments.void');
    Route::get('/invoices', 'invoices')->middleware('can:invoices.view')->name('invoices.index');
    Route::get('/invoices/{invoice}', 'invoice')->whereNumber('invoice')->middleware('can:invoices.view')->name('invoices.show');
    Route::post('/invoices', 'saveInvoice')->middleware('can:invoices.manage')->name('invoices.store');
    Route::patch('/invoices/{invoice}', 'saveInvoice')->whereNumber('invoice')->middleware('can:invoices.manage')->name('invoices.update');
    Route::post('/invoices/{invoice}/attachments', 'attach')->whereNumber('invoice')->middleware('can:invoices.manage')->name('invoices.attach');
    Route::get('/invoices/{invoice}/attachments/{attachment}', 'download')->whereNumber(['invoice', 'attachment'])->middleware('can:invoices.view')->name('invoices.download');
    Route::get('/workflow-notices', 'notices')->middleware('can:workflows.notices')->name('workflows.notices');
});

Route::middleware(['auth:sanctum', 'account.active', 'throttle:60,1'])->controller(PayrollController::class)->group(function () {
    Route::get('/staff-pay-profiles', 'profiles')->middleware('can:payroll.view')->name('payprofiles.index');
    Route::get('/staff/{staff}/pay-profile', 'profile')->whereNumber('staff')->middleware('can:payroll.view')->name('payprofiles.show');
    Route::put('/staff/{staff}/pay-profile', 'saveProfile')->whereNumber('staff')->middleware('can:payroll.prepare')->name('payprofiles.save');
    Route::get('/payroll-rates', 'rates')->middleware('can:payroll.view')->name('payroll.rates');
    Route::get('/payroll-expenses', 'expenses')->middleware('can:payroll.view')->name('payroll.expenses');
    Route::get('/payroll', 'index')->middleware('can:payroll.view')->name('payroll.index');
    Route::post('/payroll', 'store')->middleware('can:payroll.prepare')->name('payroll.store');
    Route::get('/payroll/{payroll}', 'show')->whereNumber('payroll')->middleware('can:payroll.view')->name('payroll.show');
    Route::get('/payroll/{payroll}/versions', 'versions')->whereNumber('payroll')->middleware('can:payroll.view')->name('payroll.versions');
    Route::put('/payroll/{payroll}/staff/{staff}', 'line')->whereNumber(['payroll', 'staff'])->middleware('can:payroll.prepare')->name('payroll.lines.save');
    Route::delete('/payroll/{payroll}/staff/{staff}', 'line')->whereNumber(['payroll', 'staff'])->middleware('can:payroll.prepare')->name('payroll.lines.remove');
    Route::post('/payroll/{payroll}/submit', 'submit')->whereNumber('payroll')->middleware('can:payroll.prepare')->name('payroll.submit');
    Route::post('/payroll/{payroll}/decision', 'decide')->whereNumber('payroll')->middleware('can:payroll.decide')->name('payroll.decide');
    Route::get('/payroll/{payroll}/payslips/{staff}', 'payslip')->whereNumber(['payroll', 'staff'])->middleware('can:payroll.view')->name('payroll.payslip');
    Route::post('/payroll/{payroll}/payments', 'pay')->whereNumber('payroll')->middleware('can:payroll.pay')->name('payroll.pay');
    Route::get('/director-loans', 'loans')->middleware('can:loans.view')->name('loans.index');
    Route::get('/director-loans/directors', 'directors')->middleware('can:loans.view')->name('loans.directors');
    Route::post('/director-loans', 'createLoan')->middleware('can:loans.manage')->name('loans.store');
    Route::get('/director-loans/{loan}', 'loan')->whereNumber('loan')->middleware('can:loans.view')->name('loans.show');
    Route::post('/director-loans/{loan}/decision', 'decideLoan')->whereNumber('loan')->middleware('can:loans.decide')->name('loans.decide');
    Route::post('/director-loans/{loan}/entries', 'loanEntry')->whereNumber('loan')->middleware('can:loans.manage')->name('loans.entries');
    Route::get('/staff/{staff}/advances', 'advances')->whereNumber('staff')->middleware('can:advances.view')->name('advances.show');
    Route::post('/staff/{staff}/advances', 'advance')->whereNumber('staff')->middleware('can:advances.manage')->name('advances.store');
    Route::post('/treasury-entries/{entry}/void', 'void')->whereNumber('entry')->middleware('can:treasury.manage')->name('treasury.void');
});

Route::middleware(['auth:sanctum', 'account.active', 'can:reports.view', 'throttle:30,1'])->controller(ReportController::class)->group(function () {
    Route::get('/reports', 'index')->name('reports.index');
    Route::post('/reports', 'store')->name('reports.store');
    Route::get('/reports/{report}', 'show')->whereNumber('report')->name('reports.show');
    Route::post('/reports/{report}/refresh', 'refresh')->whereNumber('report')->name('reports.refresh');
    Route::post('/reports/{report}/exports', 'export')->whereNumber('report')->name('reports.export');
    Route::get('/reports/{report}/exports/{export}', 'download')->whereNumber(['report', 'export'])->name('reports.download');
    Route::get('/reports/{report}/charts/{chart}', 'chart')->whereNumber('report')->whereIn('chart', ['revenue', 'profit_loss', 'credit_debt', 'financing', 'payment_mix', 'comparison'])->name('reports.chart');
});

Route::middleware(['auth:sanctum', 'account.active', 'can:system.monitor', 'throttle:30,1'])->prefix('operations')->controller(OperationsController::class)->group(function () {
    Route::get('/health', 'health')->name('operations.health');
    Route::post('/diagnostics', 'diagnostics')->name('operations.diagnostics');
    Route::get('/logs', 'logs')->name('operations.logs');
    Route::get('/logs/pdf', 'pdf')->name('operations.pdf');
    Route::get('/incidents', 'incidents')->name('operations.incidents');
    Route::post('/incidents/{incident}/close', 'close')->whereNumber('incident')->name('operations.close');
    Route::get('/ip-blocks', 'blocks')->name('operations.blocks');
    Route::post('/ip-blocks', 'block')->name('operations.block');
    Route::post('/ip-blocks/{block}/revoke', 'unblock')->whereNumber('block')->name('operations.unblock');
    Route::get('/scans', 'scans')->name('operations.scans');
    Route::get('/backups', 'backups')->name('operations.backups');
});
Route::post('/operations/client-events', [OperationsController::class, 'client'])
    ->middleware(['auth:sanctum', 'account.active', 'throttle:5,1'])->name('operations.client');
