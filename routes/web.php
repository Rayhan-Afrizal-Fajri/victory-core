<?php

use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DefaultSizeBreakdownController;
use App\Http\Controllers\Admin\DesignController;
use App\Http\Controllers\Admin\InvoiceController;
use App\Http\Controllers\Admin\JobTicketController;
use App\Http\Controllers\Admin\KanbanBoardController;
use App\Http\Controllers\Admin\OrderEntryController;
use App\Http\Controllers\Admin\OrderSpecificationController;
use App\Http\Controllers\Admin\PaymentController;
use App\Http\Controllers\Admin\ProductionProgressController;
use App\Http\Controllers\Admin\ProfitLossReportController;
use App\Http\Controllers\Admin\PurchasingController;
use App\Http\Controllers\Admin\SampleController;
use App\Http\Controllers\Admin\SupplierController;
use App\Http\Controllers\Admin\ImpersonationController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\CompanyProfileController;
use App\Http\Controllers\DocumentSettingsController;
use App\Http\Controllers\ManufacturingWorkController;
use App\Http\Controllers\MaterialController;
use App\Http\Controllers\Admin\ProductCategoryController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductManufacturingWorkController;
use App\Http\Controllers\ProductMaterialController;
use App\Http\Controllers\Admin\QuotationController;
use App\Http\Controllers\Admin\ProductionRunController;
use App\Http\Controllers\Admin\PesananMaterialSpecController;
use App\Http\Controllers\Admin\PesananManufacturingSpecController;
use App\Http\Controllers\Admin\PurchasingExportController;
use App\Http\Controllers\Admin\Accounting\AccountingOverviewController;
use App\Http\Controllers\Admin\Accounting\ChartOfAccountController;
use App\Http\Controllers\Admin\Accounting\JournalController;
use App\Http\Controllers\Admin\Accounting\JobCostingController;
use App\Http\Controllers\Admin\Accounting\ReceivableController;
use App\Http\Controllers\Admin\Accounting\PayableController;
use App\Http\Controllers\Admin\Accounting\ExpenseController;
use App\Http\Controllers\Admin\Accounting\FinancialReportController;
use App\Http\Controllers\Admin\Kpi\KpiExecutiveController;
use App\Http\Controllers\Admin\Kpi\KpiProductionQcController;
use App\Http\Controllers\Admin\Kpi\KpiCommercialFinancialController;
use App\Http\Controllers\Admin\Kpi\KpiSupplierController;
use App\Http\Controllers\Admin\Kpi\KpiWorkerController;
use App\Http\Controllers\Admin\Kpi\KpiAlertController;
use App\Http\Controllers\Admin\SuratJalanController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route('dashboard');
    }

    return redirect()->route('login');
})->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::resource('kanban-board', KanbanBoardController::class);

    Route::resource('users', UserController::class);
    Route::patch('/users/{user}/toggle-status', [UserController::class, 'updateStatus'])->name('users.update-status');
    Route::put('/users/{user}/password', [UserController::class, 'updatePassword'])->name('users.password.update');
    Route::post('/users/{user}/impersonate', [ImpersonationController::class, 'start'])->name('users.impersonate');
    Route::post('/impersonate/stop', [ImpersonationController::class, 'stop'])->name('impersonate.stop');
    Route::resource('roles', RoleController::class)->only(['store', 'update', 'destroy']);
    Route::resource('customers', CustomerController::class);
    Route::resource('suppliers', SupplierController::class);

    /**
     * Master Data
     */
    //Product Category
    Route::post('product-categories/import', [ProductCategoryController::class, 'import'])->name('product-categories.import');
    Route::get('product-categories/export-template', [ProductCategoryController::class, 'exportTemplate'])->name('product-categories.export-template');
    Route::resource('product-categories', ProductCategoryController::class);

    // Product/Article Master
    Route::post('products/import', [ProductController::class, 'import'])->name('products.import');
    Route::get('products/export-template', [ProductController::class, 'exportTemplate'])->name('products.export-template');
    Route::post('products/import-conflicts/{conflict}/keep', [ProductController::class, 'keepImportConflict'])->name('products.import-conflicts.keep');
    Route::post('products/import-conflicts/{conflict}/separate', [ProductController::class, 'separateImportConflict'])->name('products.import-conflicts.separate');
    Route::post('products/import-conflicts/bulk', [ProductController::class, 'bulkImportConflictAction'])->name('products.import-conflicts.bulk');
    Route::resource('products', ProductController::class);
    // Update status (Aktif / Nonaktif)
    Route::patch('/products/{product}/toggle-status', [ProductController::class, 'updateStatus'])
        ->name('products.update-status');
    // Update pola (Tersedia / Tidak Tersedia)
    Route::patch('/products/{product}/toggle-pattern', [ProductController::class, 'updatePattern'])
        ->name('products.update-pattern');

    // Material Master
    Route::resource('materials', MaterialController::class);
    Route::patch('/materials/{material}/toggle-active', [MaterialController::class, 'toggleActive'])
        ->name('materials.toggle-active');

    // Company Profile Master
    Route::resource('company-profiles', CompanyProfileController::class);

    // Document Settings (TTD, penandatangan, cap): global + override per company profile
    Route::get('document-settings', [DocumentSettingsController::class, 'index'])->name('document-settings.index');
    Route::put('document-settings/global', [DocumentSettingsController::class, 'updateGlobal'])->name('document-settings.global.update');
    Route::put('document-settings/{companyProfile}', [DocumentSettingsController::class, 'update'])->name('document-settings.update');

    // Default Size Breakdown Master
    Route::resource('size-breakdowns', DefaultSizeBreakdownController::class);
    Route::post('/size-breakdowns/reorder', [DefaultSizeBreakdownController::class, 'reorder'])
        ->name('size-breakdowns.reorder');

    // Manufacturing Work Master
    Route::resource('manufacturing-works', ManufacturingWorkController::class);
    Route::patch('/manufacturing-works/{manufacturingWork}/toggle-active', [ManufacturingWorkController::class, 'toggleActive'])
        ->name('manufacturing-works.toggle-active');

    // Product Materials (BOM)
    Route::resource('product-materials', ProductMaterialController::class)->only(['store', 'update', 'destroy']);

    // Product Manufacturing Works (BOM)
    Route::resource('product-manufacturing-works', ProductManufacturingWorkController::class)->only(['store', 'update', 'destroy']);

    Route::post('/product-manufacturing-works/reorder', [ProductManufacturingWorkController::class, 'reorder'])
        ->name('product-manufacturing-works.reorder');

    Route::resource('order-entry', OrderEntryController::class);
    
    // Route::resource('purchasings', PurchasingController::class);
    Route::resource('production-progress', ProductionProgressController::class);

    Route::resource('purchase-orders', JobTicketController::class);


    /**
     * For detail purchase-orders
     */
    Route::patch(
        '/pesanan/{id}/update-status',
        [JobTicketController::class, 'updateStatus']
    )->name('pesanan.update-status');

    Route::post('/pesanan/{id}/specifications', [OrderSpecificationController::class, 'updateSync'])->name('specifications.sync');

    Route::post('/pesanan/{id}/designs', [DesignController::class, 'store'])->name('designs.store');
    Route::get('/pesanan/{pesanan}/designs/export-pdf', [DesignController::class, 'exportPdf'])->name('designs.export-pdf');
    Route::get('/pesanan/{design}/design/export-pdf', [DesignController::class, 'exportDesignPdf'])->name('design.export-pdf');
    Route::delete('/designs/{design}', [DesignController::class, 'destroy'])
        ->name('design.destroy');
    Route::patch(
        '/designs/{id}/approve-design',
        [DesignController::class, 'approveDesign']
    )->name('designs.approve');
    Route::patch('/designs/{id}/request-revision', [DesignController::class, 'requestRevision'])
    ->name('designs.revision');

    Route::post('/pesanan/{pesanan}/sync-article', [DesignController::class, 'syncArticle'])
        ->name('designs.sync-article');
        
    Route::post('/pesanan/{pesanan}/lock-bom', [DesignController::class, 'lockBOM'])
        ->name('designs.lock-bom');

    Route::patch('/pesanan/{pesanan}/owner-selling-price', [DesignController::class, 'updateOwnerSellingPrice'])
        ->name('designs.owner-selling-price');

    /**
     * Specs
     */

    Route::post('/pesanan/{pesanan}/material-specs', [PesananMaterialSpecController::class, 'store'])
    ->name('pesanan.material-specs.store');

    Route::patch('/design-material-specs/{spec}', [PesananMaterialSpecController::class, 'update'])
        ->name('design-material-specs.update');

    Route::delete('/design-material-specs/{spec}', [PesananMaterialSpecController::class, 'destroy'])
        ->name('design-material-specs.destroy');


    Route::post('/pesanan/{pesanan}/manufacturing-specs', [PesananManufacturingSpecController::class, 'store'])
        ->name('pesanan.manufacturing-specs.store');

    Route::patch('/design-manufacturing-specs/{spec}', [PesananManufacturingSpecController::class, 'update'])
        ->name('design-manufacturing-specs.update');

    /**
     * Quotations
     */

    Route::get('/quotations', [QuotationController::class, 'index'])->name('quotations.index');
    Route::post('/quotations', [QuotationController::class, 'store'])->name('quotations.store');

    Route::post('/purchase-orders/{job_ticket}/quotations/generate', [QuotationController::class, 'generate'])
        ->name('quotations.generate');

    Route::post('/purchase-orders/{job_ticket}/quotations/{quotation}/attach', [QuotationController::class, 'attachDraft'])
        ->name('quotations.attach-draft');

    Route::patch('/quotations/{quotation}', [QuotationController::class, 'update'])
        ->name('quotations.update');

    Route::patch('/quotations/{quotation}/approve', [QuotationController::class, 'approve'])
        ->name('quotations.approve');

    Route::patch('/quotations/{quotation}/undo-approve', [QuotationController::class, 'undoApprove'])
        ->name('quotations.undoApprove');

    Route::patch('/quotations/{quotation}/reject', [QuotationController::class, 'reject'])
        ->name('quotations.reject');

    Route::get('/quotations/{quotation}/print', [QuotationController::class, 'print'])
        ->name('quotations.print');

    Route::get('/quotations/{quotation}/export-word', [QuotationController::class, 'exportWord'])
        ->name('quotations.export-word');

    Route::delete('/quotations/{quotation}', [QuotationController::class, 'destroy'])
        ->name('quotations.destroy');

    

    /**
     * Samples
     */
    // Route::post('/pesanan/{id}/samples', [SampleController::class, 'store'])
    //     ->name('samples.store');

    Route::post('/samples/{sample}/media', [SampleController::class, 'storeMedia'])
        ->name('samples.media.store');

    Route::delete('/samples/{sample}/media', [SampleController::class, 'deleteMedia'])
        ->name('samples.media.delete');

    Route::patch('/samples/{sample}/start', [SampleController::class, 'start'])
        ->name('samples.start');

    Route::patch('/samples/{sample}/complete', [SampleController::class, 'complete'])
        ->name('samples.complete');

    // Route::patch('/samples/{sample}', [SampleController::class, 'update'])
    //     ->name('samples.update');

    // Route::delete('/sample/{sample}', [SampleController::class, 'destroy'])
    //     ->name('samples.destroy');

    Route::post('/samples/{id}/delivery', [SampleController::class, 'ship'])
        ->name('samples.delivery.store');

    Route::patch('/samples/{id}/mark-delivered', [SampleController::class, 'markDelivered'])
        ->name('samples.delivery.delivered');

    Route::patch('/samples/{id}/approve', [SampleController::class, 'approve'])
        ->name('samples.approve');

    Route::patch('/samples/{id}/revision', [SampleController::class, 'requestRevision'])
        ->name('samples.revision');

    Route::patch('/samples/{id}/reject', [SampleController::class, 'reject'])
        ->name('samples.reject');


    /**
     * Invoices
     */
    Route::resource('invoices', InvoiceController::class)->only([
        'index',
        'store',
        'update'
    ]);

    Route::patch('/invoices/{invoice}/cancel', [InvoiceController::class, 'cancel'])
        ->name('invoices.cancel');
    
    Route::get('/invoices/{invoice}/print', [InvoiceController::class, 'print'])
        ->name('invoices.print');

    Route::get('/invoices/{invoice}/export-word', [InvoiceController::class, 'exportWord'])
        ->name('invoices.export-word');

    /**
     * Payment
     */
    Route::post('/invoices/{id}/payments', [PaymentController::class, 'store'])
        ->name('invoices.payments.store');

    Route::patch('/payments/{id}/verify', [PaymentController::class, 'verifyPayment'])
        ->name('payments.verify');

    Route::patch('/payments/{id}/reject', [PaymentController::class, 'rejectPayment'])
        ->name('payments.reject');

    Route::patch('/payments/{payment}', [PaymentController::class, 'update'])
        ->name('payments.update');

    Route::delete('/payments/{payment}', [PaymentController::class, 'destroy'])
        ->name('payments.destroy');

    //delivery
    Route::patch('/samples/{sample}/delivery', [SampleController::class, 'updateDelivery'])
        ->name('samples.delivery.update');

    Route::delete('/samples/{sample}/delivery', [SampleController::class, 'cancelDelivery'])
        ->name('samples.delivery.cancel');

    //gallery
    Route::delete('/samples/media/{media}', [SampleController::class, 'deleteMedia'])
        ->name('samples.media.destroy');


    /**
     * Purchasing
     */
    Route::post('/pesanan/{pesanan}/purchasings/generate-from-bom', [PurchasingController::class, 'generateFromBom'])
    ->name('purchasings.generate-from-bom');

    Route::patch('/purchasings/{purchasing}/po', [PurchasingController::class, 'updatePoItem'])
        ->name('purchasings.update-po-item');

    Route::get('/purchasings', [PurchasingController::class, 'index'])
    ->name('purchasings.index');

    Route::post('/pesanan/{pesanan}/purchasings', [PurchasingController::class, 'store'])
    ->name('purchasings.store');

    Route::patch('/purchasings/{purchasing}', [PurchasingController::class, 'update'])
        ->name('purchasings.update');

    Route::delete('/purchasings/{purchasing}', [PurchasingController::class, 'destroy'])
        ->name('purchasings.destroy');

    Route::patch('/purchasings/{purchasing}/mark-ordered', [PurchasingController::class, 'markOrdered'])
        ->name('purchasings.mark-ordered');

    Route::patch('/purchasings/{purchasing}/undo-mark-ordered', [PurchasingController::class, 'undoMarkOrdered'])
        ->name('purchasings.undo-mark-ordered');

    Route::patch('/purchasings/{purchasing}/mark-production-ordered', [PurchasingController::class, 'markProductionOrdered'])
        ->name('purchasings.mark-production-ordered');

    Route::patch('/purchasings/{purchasing}/undo-mark-production-ordered', [PurchasingController::class, 'undoMarkProductionOrdered'])
        ->name('purchasings.undo-mark-production-ordered');

    Route::post('/purchasings/{purchasing}/receivings', [PurchasingController::class, 'storeReceiving'])
        ->name('purchasings.receivings.store');

    Route::delete('/material-receivings/{receiving}', [PurchasingController::class, 'destroyReceiving'])
        ->name('material-receivings.destroy');

    Route::get('/export/purchasing', [PurchasingExportController::class, 'export'])->name('export.purchasing');

    /**
     * Production Run
     */

    Route::post('/purchase-orders/{job_ticket}/production/sample-run', [ProductionRunController::class, 'ensureSampleRun'])
        ->name('purchase-orders.sample-run');

    Route::post('/purchase-orders/{job_ticket}/production/mass-run', [ProductionRunController::class, 'ensureProductionRun'])
        ->name('purchase-orders.mass-run');

    // Update status proses (in_progress, completed)
    Route::patch('/production-processes/{process}', [ProductionRunController::class, 'updateProcess'])
        ->name('production-processes.update');

    Route::patch('/production-run-processes/{process}/start', [ProductionRunController::class, 'startProcess'])
        ->name('production-run-processes.start');

    Route::patch('/production-run-processes/{process}/complete', [ProductionRunController::class, 'completeProcess'])
        ->name('production-run-processes.complete');

    Route::patch('/production-run-processes/{process}/qc', [ProductionRunController::class, 'submitQc'])
        ->name('production-run-processes.qc');

    // Penyelesaian Akhir & Pengiriman
    Route::post('/production-runs/{run}/pack', [ProductionRunController::class, 'packRun'])
        ->name('production-runs.pack');
        
    Route::post('/production-runs/{run}/deliver', [ProductionRunController::class, 'deliverRun'])
        ->name('production-runs.deliver');

    Route::patch('/production-runs/{run}/packing', [ProductionRunController::class, 'completePacking'])
        ->name('production-runs.packing');

    Route::patch('/production-runs/{run}/delivery', [ProductionRunController::class, 'submitDelivery'])
        ->name('production-runs.delivery');

    Route::patch('/production-runs/{run}/mark-delivered', [ProductionRunController::class, 'markDelivered'])
        ->name('production-runs.mark-delivered');

    Route::patch('/production-runs/{run}/approve-sample', [ProductionRunController::class, 'approveSample'])
        ->name('production-runs.approve-sample');

    Route::patch('/production-runs/{run}/revision-sample', [ProductionRunController::class, 'requestSampleRevision'])
        ->name('production-runs.revision-sample');

    Route::patch('/production-runs/{run}/reject-sample', [ProductionRunController::class, 'rejectSample'])
        ->name('production-runs.reject-sample');

    // Production Runs Board (Worker & QC)
    Route::get('/production-runs/board', [ProductionRunController::class, 'boardIndex'])
        ->name('production-runs.board');

    // Surat Jalan / Delivery Order Documents & Actions
    Route::get('/surat-jalan/{id}/print', [SuratJalanController::class, 'print'])
        ->name('surat-jalan.print');
    Route::get('/surat-jalan/{id}/download', [SuratJalanController::class, 'download'])
        ->name('surat-jalan.download');
    Route::get('/surat-jalan/{id}/export-word', [SuratJalanController::class, 'exportWord'])
        ->name('surat-jalan.export-word');
    Route::get('/job-tickets/{jobTicket}/surat-jalan/print', [SuratJalanController::class, 'printForJobTicket'])
        ->name('job-tickets.surat-jalan.print');
    Route::get('/job-tickets/{jobTicket}/surat-jalan/download', [SuratJalanController::class, 'downloadForJobTicket'])
        ->name('job-tickets.surat-jalan.download');
    Route::get('/job-tickets/{jobTicket}/surat-jalan/export-word', [SuratJalanController::class, 'exportWordForJobTicket'])
        ->name('job-tickets.surat-jalan.export-word');
    Route::get('/production-runs/{run}/surat-jalan/print', [SuratJalanController::class, 'printForProductionRun'])
        ->name('production-runs.surat-jalan.print');
    Route::get('/production-runs/{run}/surat-jalan/download', [SuratJalanController::class, 'downloadForProductionRun'])
        ->name('production-runs.surat-jalan.download');
    Route::patch('/surat-jalan/{id}', [SuratJalanController::class, 'update'])
        ->name('surat-jalan.update');

    /**
     * End of detail job tickets
     */
        
    
    Route::resource('profit-loss-report', ProfitLossReportController::class);



    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markAsRead'])->name('notifications.markAsRead');
    Route::patch('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])->name('notifications.markAllAsRead');

    /**
     * STAGE 2: ACCOUNTING MODULE
     */
    Route::prefix('admin/accounting')->name('accounting.')->group(function () {
        Route::get('/', [AccountingOverviewController::class, 'index'])->name('index');
        Route::post('/sync', [AccountingOverviewController::class, 'sync'])->name('sync');
        
        Route::get('/coa', [ChartOfAccountController::class, 'index'])->name('coa');
        Route::post('/coa', [ChartOfAccountController::class, 'store'])->name('coa.store');
        Route::put('/coa/{account}', [ChartOfAccountController::class, 'update'])->name('coa.update');
        Route::delete('/coa/{account}', [ChartOfAccountController::class, 'destroy'])->name('coa.destroy');

        Route::get('/journals', [JournalController::class, 'index'])->name('journals');
        Route::post('/journals', [JournalController::class, 'store'])->name('journals.store');

        Route::get('/costing', [JobCostingController::class, 'index'])->name('costing');

        Route::get('/receivables', [ReceivableController::class, 'index'])->name('receivables');
        Route::get('/receivables/{invoice}/statement', [ReceivableController::class, 'exportStatement'])->name('receivables.statement');

        Route::get('/payables', [PayableController::class, 'index'])->name('payables');
        Route::post('/payables/{bill}/payment', [PayableController::class, 'recordPayment'])->name('payables.payment');

        Route::get('/expenses', [ExpenseController::class, 'index'])->name('expenses');
        Route::post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store');

        Route::get('/reports', [FinancialReportController::class, 'index'])->name('reports');
        Route::get('/reports/export/pdf', [FinancialReportController::class, 'exportPdf'])->name('reports.export.pdf');
    });

    /**
     * STAGE 2: KPI & ANALYTICS MODULE
     */
    Route::prefix('admin/kpi')->name('kpi.')->group(function () {
        Route::get('/', [KpiExecutiveController::class, 'index'])->name('index');
        Route::get('/executive', [KpiExecutiveController::class, 'index'])->name('executive');
        Route::get('/production-qc', [KpiProductionQcController::class, 'index'])->name('production-qc');
        Route::get('/commercial-financial', [KpiCommercialFinancialController::class, 'index'])->name('commercial-financial');
        Route::get('/suppliers', [KpiSupplierController::class, 'index'])->name('suppliers');
        Route::get('/suppliers/export/scorecard', [KpiSupplierController::class, 'exportScorecard'])->name('suppliers.export.scorecard');
        Route::get('/workers', [KpiWorkerController::class, 'index'])->name('workers');
        Route::get('/workers/export/slip', [KpiWorkerController::class, 'exportSlip'])->name('workers.export.slip');
        Route::post('/alerts/{id}/acknowledge', [KpiAlertController::class, 'acknowledge'])->name('alerts.acknowledge');
        Route::post('/targets', [KpiAlertController::class, 'saveTargets'])->name('targets.save');
    });
});

/**
 * Stage 2 Direct Prototype Preview Routes (Accessible without login if presenting quickly)
 */
Route::prefix('prototype/accounting')->group(function () {
    Route::get('/', [AccountingOverviewController::class, 'index']);
    Route::get('/coa', [ChartOfAccountController::class, 'index']);
    Route::get('/journals', [JournalController::class, 'index']);
    Route::get('/costing', [JobCostingController::class, 'index']);
    Route::get('/receivables', [ReceivableController::class, 'index']);
    Route::get('/receivables/{invoice}/statement', [ReceivableController::class, 'exportStatement']);
    Route::get('/payables', [PayableController::class, 'index']);
    Route::get('/expenses', [ExpenseController::class, 'index']);
    Route::get('/reports', [FinancialReportController::class, 'index']);
    Route::get('/reports/export/pdf', [FinancialReportController::class, 'exportPdf']);
});

Route::prefix('prototype/kpi')->group(function () {
    Route::get('/', [KpiExecutiveController::class, 'index']);
    Route::get('/executive', [KpiExecutiveController::class, 'index']);
    Route::get('/production-qc', [KpiProductionQcController::class, 'index']);
    Route::get('/commercial-financial', [KpiCommercialFinancialController::class, 'index']);
    Route::get('/suppliers', [KpiSupplierController::class, 'index']);
    Route::get('/suppliers/export/scorecard', [KpiSupplierController::class, 'exportScorecard']);
    Route::get('/workers', [KpiWorkerController::class, 'index']);
    Route::get('/workers/export/slip', [KpiWorkerController::class, 'exportSlip']);
});

require __DIR__.'/settings.php';

Route::fallback(function () {
    return Inertia::render('errors/NotFound')->toResponse(request())->setStatusCode(404);
});
