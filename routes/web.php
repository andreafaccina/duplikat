<?php

use App\Http\Controllers\AccountSecurityController;
use App\Http\Controllers\AdminCustomerController;
use App\Http\Controllers\AlertPreferenceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\BillingLifecycleController;
use App\Http\Controllers\BillingPlanController;
use App\Http\Controllers\BillingProviderController;
use App\Http\Controllers\BillingReceiptController;
use App\Http\Controllers\BillingRefundController;
use App\Http\Controllers\CTraderController;
use App\Http\Controllers\EconomicEquityReportController;
use App\Http\Controllers\EconomicReportController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\ExecutionReportController;
use App\Http\Controllers\MonitoringController;
use App\Http\Controllers\OperationalAlertController;
use App\Http\Controllers\PaperExecutionRecoveryController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\ReportExportController;
use App\Http\Controllers\RuleTemplateController;
use App\Http\Controllers\RuleVolumePreviewController;
use App\Http\Controllers\SetupGuideController;
use App\Http\Controllers\SymbolMappingController;
use App\Http\Controllers\TerminalController;
use App\Http\Controllers\TradingController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('app');
});
Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])->whereNumber('id')->where('hash', '[a-f0-9]{40}')
    ->middleware(['signed:relative', 'throttle:verification-link'])->name('verification.verify');

// Session authenticated JSON API, deliberately in web middleware for CSRF.
Route::prefix('api/v1')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:registration');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/forgot-password', [PasswordController::class, 'forgot'])->middleware('throttle:password-recovery')->block(10, 10);
    Route::post('/reset-password', [PasswordController::class, 'reset'])->middleware('throttle:password-recovery')->block(10, 10);
    Route::post('/two-factor/challenge', [AuthController::class, 'challenge'])->middleware('throttle:two-factor-challenge')->block(10, 10);
    Route::delete('/two-factor/challenge', [AuthController::class, 'cancelChallenge'])->block(10, 10);
    Route::middleware(['auth', 'session.current', 'throttle:trading-api'])->group(function () {
        Route::get('/security', [AccountSecurityController::class, 'index']);
        Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])->middleware('throttle:verification-resend');
        Route::patch('/security/password', [PasswordController::class, 'change'])->middleware('throttle:security-sensitive')->block(10, 10);
        Route::post('/security/two-factor/setup', [AccountSecurityController::class, 'setup'])->middleware(['verified.setup', 'throttle:security-sensitive'])->block(10, 10);
        Route::post('/security/two-factor/confirm', [AccountSecurityController::class, 'confirm'])->middleware(['verified.setup', 'throttle:security-sensitive'])->block(10, 10);
        Route::delete('/security/two-factor', [AccountSecurityController::class, 'disable'])->middleware('throttle:security-sensitive')->block(10, 10);
        Route::post('/security/two-factor/recovery-codes', [AccountSecurityController::class, 'recoveryCodes'])->middleware('throttle:security-sensitive')->block(10, 10);
        Route::get('/billing', [BillingController::class, 'index']);
        Route::post('/billing/checkout', [BillingController::class, 'checkout'])->middleware(['verified.setup', 'throttle:billing-checkout']);
        Route::post('/billing/portal', [BillingController::class, 'portal'])->middleware('throttle:billing-checkout');
        Route::post('/billing/subscription/cancel', [BillingController::class, 'cancel'])->middleware('throttle:billing-checkout');
        Route::post('/billing/plan-changes/quote', [BillingLifecycleController::class, 'quote'])->middleware(['verified.setup', 'throttle:billing-lifecycle']);
        Route::post('/billing/plan-changes', [BillingLifecycleController::class, 'store'])->middleware(['verified.setup', 'throttle:billing-lifecycle']);
        Route::post('/billing/plan-changes/{id}/refresh', [BillingLifecycleController::class, 'refresh'])->whereNumber('id')->middleware(['verified.setup', 'throttle:billing-lifecycle']);
        Route::delete('/billing/plan-changes/{id}', [BillingLifecycleController::class, 'destroy'])->whereNumber('id')->middleware(['verified.setup', 'throttle:billing-lifecycle']);
        Route::get('/billing/receipts/{id}', [BillingReceiptController::class, 'show'])->whereNumber('id');
        Route::post('/admin/billing-invoices/{id}/refunds', [BillingRefundController::class, 'store'])->whereNumber('id')->middleware(['verified.setup', 'throttle:admin-support']);
        Route::get('/admin/billing-invoices', [BillingRefundController::class, 'index'])->middleware(['verified.setup', 'throttle:admin-support']);
        Route::post('/admin/billing-refunds/{id}/refresh', [BillingRefundController::class, 'refresh'])->whereNumber('id')->middleware(['verified.setup', 'throttle:admin-support']);
        Route::get('/admin/billing-providers', [BillingProviderController::class, 'index']);
        Route::patch('/admin/billing-providers/{code}', [BillingProviderController::class, 'update'])->whereIn('code', ['stripe', 'paypal', 'bancasella'])->middleware('verified.setup');
        Route::get('/admin/billing-plans', [BillingPlanController::class, 'index']);
        Route::get('/admin/customers', [AdminCustomerController::class, 'index']);
        Route::get('/admin/customers/{id}', [AdminCustomerController::class, 'show'])->whereNumber('id');
        Route::patch('/admin/customers/{id}/copy-pause', [AdminCustomerController::class, 'pause'])->whereNumber('id')
            ->middleware(['verified.setup', 'throttle:admin-support']);
        Route::post('/admin/billing-plans', [BillingPlanController::class, 'store'])->middleware('verified.setup');
        Route::patch('/admin/billing-plans/{id}', [BillingPlanController::class, 'update'])->whereNumber('id')->middleware('verified.setup');
        Route::get('/terminals', [TerminalController::class, 'index']);
        Route::post('/terminals', [TerminalController::class, 'store'])->middleware('verified.setup');
        Route::post('/terminals/{id}/rotate', [TerminalController::class, 'rotate'])->whereNumber('id')->middleware('verified.setup');
        Route::delete('/terminals/{id}', [TerminalController::class, 'destroy'])->whereNumber('id');
        Route::post('/terminal-commands/{id}/retry', [TerminalController::class, 'retry'])->whereNumber('id');
        Route::get('/terminals/download/{platform}', [TerminalController::class, 'download'])->whereIn('platform', ['mt4', 'mt5', 'common', 'risk', 'netting', 'events', 'history-mt4', 'history-mt5', 'financial-common']);
        Route::get('/ctrader/status', [CTraderController::class, 'status'])->name('ctrader.status');
        Route::get('/ctrader/connect', [CTraderController::class, 'redirect'])->middleware('verified.setup')->name('ctrader.connect');
        Route::get('/ctrader/callback', [CTraderController::class, 'callback'])->name('ctrader.callback');
        Route::post('/ctrader/sync', [CTraderController::class, 'sync'])->middleware(['verified.setup', 'throttle:ctrader-sync']);
        Route::post('/ctrader/maintenance', [CTraderController::class, 'maintenance'])->middleware(['verified.setup', 'throttle:ctrader-sync']);
        Route::post('/ctrader/financial-sync', [CTraderController::class, 'financialSync'])->middleware(['verified.setup', 'throttle:ctrader-sync']);
        Route::delete('/ctrader/connection', [CTraderController::class, 'disconnect']);
        Route::post('/ctrader/commands/{id}/retry', [CTraderController::class, 'retry'])->whereNumber('id');
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/overview', [TradingController::class, 'overview']);
        Route::get('/setup-guide', [SetupGuideController::class, 'index'])->name('setup-guide.index');
        Route::get('/monitoring', [MonitoringController::class, 'index']);
        Route::get('/alerts', [OperationalAlertController::class, 'index']);
        Route::patch('/alerts/{id}/read', [OperationalAlertController::class, 'read'])->whereNumber('id');
        Route::get('/alert-preferences', [AlertPreferenceController::class, 'index']);
        Route::patch('/alert-preferences', [AlertPreferenceController::class, 'update']);
        Route::get('/accounts', [TradingController::class, 'accounts']);
        Route::get('/symbol-mappings', [SymbolMappingController::class, 'index']);
        Route::post('/accounts', [TradingController::class, 'createAccount']);
        Route::patch('/accounts/{id}', [TradingController::class, 'updateAccount'])->whereNumber('id');
        Route::post('/rules', [TradingController::class, 'createRule']);
        Route::patch('/rules/{id}', [TradingController::class, 'updateRule'])->whereNumber('id');
        Route::post('/rule-volume-preview', [RuleVolumePreviewController::class, 'show'])
            ->middleware('throttle:rule-volume-preview')->name('rule-volume-preview.show');
        Route::get('/rule-templates', [RuleTemplateController::class, 'index'])->name('rule-templates.index');
        Route::post('/rule-templates', [RuleTemplateController::class, 'store'])->middleware('throttle:rule-template-create')->name('rule-templates.store');
        Route::delete('/rule-templates/{id}', [RuleTemplateController::class, 'destroy'])->whereNumber('id')
            ->middleware('throttle:rule-template-control')->name('rule-templates.destroy');
        Route::put('/copy-pause', [TradingController::class, 'pause']);
        Route::post('/paper-events', [TradingController::class, 'event']);
        Route::get('/executions', [TradingController::class, 'executions']);
        Route::post('/paper-executions/{id}/retry', [PaperExecutionRecoveryController::class, 'retry'])->whereNumber('id')
            ->middleware('throttle:paper-recovery');
        Route::get('/execution-reports', [ExecutionReportController::class, 'index'])->name('execution-reports.index');
        Route::get('/economic-reports/summary', [EconomicReportController::class, 'summary'])->middleware('throttle:economic-report')->name('economic-reports.summary');
        Route::get('/economic-reports/equity', [EconomicEquityReportController::class, 'show'])->middleware('throttle:economic-report')->name('economic-reports.equity');
        Route::get('/economic-reports/deals', [EconomicReportController::class, 'deals'])->middleware('throttle:economic-report')->name('economic-reports.deals');
        Route::get('/economic-reports/export', [EconomicReportController::class, 'export'])->middleware('throttle:execution-report-export')->name('economic-reports.export');
        Route::get('/execution-reports/export', [ExecutionReportController::class, 'export'])->middleware('throttle:execution-report-export')->name('execution-reports.export');
        Route::get('/report-exports', [ReportExportController::class, 'index'])->name('report-exports.index');
        Route::post('/report-exports', [ReportExportController::class, 'store'])->middleware('throttle:report-export-create')->name('report-exports.store');
        Route::get('/report-exports/{id}/download', [ReportExportController::class, 'download'])->whereNumber('id')
            ->middleware('throttle:report-export-control')->name('report-exports.download');
        Route::post('/report-exports/{id}/cancel', [ReportExportController::class, 'cancel'])->whereNumber('id')
            ->middleware('throttle:report-export-control')->name('report-exports.cancel');
        Route::get('/audit', [TradingController::class, 'auditEntries']);
    });
});
