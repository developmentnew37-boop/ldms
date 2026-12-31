<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\BatchController;
use App\Http\Controllers\CampaignCategoryController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\CampaignDomainController;
use App\Http\Controllers\CampaignDomainImportController;
use App\Http\Controllers\CampaignGroupController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DomainController;
use App\Http\Controllers\DomainImportController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\LiveStateController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\WebhookPageController;
use App\Http\Controllers\WpBatchController;
use App\Http\Controllers\WpCategoryController;
use App\Http\Controllers\WpDomainController;
use App\Http\Controllers\WpDomainImportController;
use App\Http\Controllers\WpGroupController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'home')->name('home');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');

    Route::get('/forgot-password', [NewPasswordController::class, 'requestForm'])->name('password.request');
    Route::post('/forgot-password', [NewPasswordController::class, 'email'])->name('password.email');
    Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
    Route::post('/reset-password', [NewPasswordController::class, 'store'])->name('password.update');
});

Route::middleware('pending.verification')->group(function (): void {
    Route::get('/email/verify', [EmailVerificationController::class, 'notice'])->name('verification.notice');
    Route::post('/email/verify/resend', [EmailVerificationController::class, 'resend'])->name('verification.resend');
    Route::post('/email/verify/continue', [EmailVerificationController::class, 'continueSignIn'])->name('verification.continue');
});

Route::middleware(['signed', 'guest'])->group(function (): void {
    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'show'])
        ->whereNumber('id')
        ->name('verification.show');
    Route::post('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'confirm'])
        ->whereNumber('id')
        ->name('verification.confirm');
});

Route::middleware('pending.otp')->group(function (): void {
    Route::get('/otp', [OtpController::class, 'show'])->name('otp.show');
    Route::post('/otp', [OtpController::class, 'store'])->name('otp.store');
    Route::post('/otp/resend', [OtpController::class, 'resend'])->name('otp.resend');
});

Route::post('/logout', LogoutController::class)->middleware('auth')->name('logout');

Route::post('/webhooks/domains', [WebhookController::class, 'store'])
    ->middleware(['webhook.secret', 'throttle:30,1'])
    ->name('webhooks.domains.store');
Route::get('/webhooks/secret', [WebhookController::class, 'secret'])
    ->middleware(['webhook.secret', 'throttle:30,1'])
    ->name('webhooks.secret');

Route::middleware(['auth', 'confirmed'])->group(function (): void {
    Route::get('/admin', [DashboardController::class, 'index'])->name('admin.dashboard');
    Route::get('/admin/dashboard/batches', [DashboardController::class, 'batches'])->middleware('throttle:60,1')->name('admin.dashboard.batches');
    Route::get('/admin/batches', [BatchController::class, 'index'])->name('admin.batches.index');
    Route::post('/admin/batches', [BatchController::class, 'store'])->middleware('throttle:10,1')->name('admin.batches.store');
    Route::post('/admin/batches/auto-retry-partial', [BatchController::class, 'autoRetryPartial'])->middleware('throttle:10,1')->name('admin.batches.auto-retry-partial');
    Route::get('/admin/batches/live-state', [LiveStateController::class, 'batches'])->middleware('throttle:60,1,live-updates')->name('admin.batches.live-state');
    Route::get('/admin/batches/{batch}/analysis', [BatchController::class, 'analysis'])->name('admin.batches.analysis');
    Route::get('/admin/batches/{batch}/analysis/links', [BatchController::class, 'analysisLinks'])->middleware('throttle:60,1')->name('admin.batches.analysis.links');
    Route::get('/admin/batches/{batch}/analysis/domains', [BatchController::class, 'analysisDomains'])->middleware('throttle:60,1,live-updates')->name('admin.batches.analysis.domains');
    Route::get('/admin/batches/{batch}/link-operations', [BatchController::class, 'linkOperations'])->name('admin.batches.link-operations');
    Route::get('/admin/batches/{batch}/link-operations/rows', [BatchController::class, 'linkOperationsRows'])->middleware('throttle:60,1')->name('admin.batches.link-operations.rows');
    Route::post('/admin/batches/{batch}/pause', [BatchController::class, 'pause'])->middleware('throttle:20,1')->name('admin.batches.pause');
    Route::post('/admin/batches/{batch}/resume', [BatchController::class, 'resume'])->middleware('throttle:20,1')->name('admin.batches.resume');
    Route::post('/admin/batches/{batch}/retry-failed', [BatchController::class, 'retryFailed'])->middleware('throttle:10,1')->name('admin.batches.retry-failed');
    Route::post('/admin/batches/{batch}/remove-domains', [BatchController::class, 'removeDomains'])->middleware('throttle:10,1')->name('admin.batches.remove-domains');
    Route::post('/admin/batches/{batch}/remove-links', [BatchController::class, 'removeLinks'])->middleware('throttle:10,1')->name('admin.batches.remove-links');
    Route::post('/admin/batches/{batch}/retry-link-removals', [BatchController::class, 'retryLinkRemovals'])->middleware('throttle:10,1')->name('admin.batches.retry-link-removals');
    Route::post('/admin/batches/{batch}/update-link', [BatchController::class, 'updateLink'])->middleware('throttle:10,1')->name('admin.batches.update-link');
    Route::post('/admin/batches/{batch}/retry-link-updates', [BatchController::class, 'retryLinkUpdates'])->middleware('throttle:10,1')->name('admin.batches.retry-link-updates');
    Route::post('/admin/batches/{batch}/retry-remote-delete', [BatchController::class, 'retryRemoteDelete'])->middleware('throttle:10,1')->name('admin.batches.retry-remote-delete');
    Route::post('/admin/batches/{batch}/domains/{domain}/retry-remote-delete', [BatchController::class, 'retryDomainRemoteDelete'])->middleware('throttle:10,1')->name('admin.batches.domains.retry-remote-delete');
    Route::post('/admin/batches/{batch}/domains/{domain}/force-abandon-remote-delete', [BatchController::class, 'forceAbandonDomainRemoteDelete'])->middleware('throttle:10,1')->name('admin.batches.domains.force-abandon-remote-delete');
    Route::post('/admin/batches/{batch}/domains/{domain}/force-abandon-link-operation', [BatchController::class, 'forceAbandonLinkOperation'])->middleware('throttle:10,1')->name('admin.batches.domains.force-abandon-link-operation');
    Route::post('/admin/batches/{batch}/cancel-remote-delete', [BatchController::class, 'cancelRemoteDelete'])->middleware('throttle:10,1')->name('admin.batches.cancel-remote-delete');
    Route::get('/admin/batches/{batch}', [BatchController::class, 'show'])->name('admin.batches.show');
    Route::delete('/admin/batches/{batch}', [BatchController::class, 'destroy'])->middleware('throttle:20,1')->name('admin.batches.destroy');
    Route::get('/admin/domains', [DomainController::class, 'index'])->middleware('throttle:60,1')->name('admin.domains.index');
    Route::post('/admin/domains', [DomainController::class, 'store'])->middleware('throttle:20,1')->name('admin.domains.store');
    Route::get('/admin/domains/export', [DomainController::class, 'export'])->middleware('throttle:10,1')->name('admin.domains.export');
    Route::get('/admin/domains/transfer-options', [DomainController::class, 'transferOptions'])->middleware('throttle:60,1')->name('admin.domains.transfer-options');
    Route::post('/admin/domains/transfer-category', [DomainController::class, 'transferCategory'])->middleware('throttle:10,1')->name('admin.domains.transfer-category');
    Route::post('/admin/domains/transfer-group', [DomainController::class, 'transferGroup'])->middleware('throttle:10,1')->name('admin.domains.transfer-group');
    Route::post('/admin/domains/bulk-retry', [DomainController::class, 'bulkRetry'])->middleware('throttle:10,1')->name('admin.domains.bulk-retry');
    Route::post('/admin/domains/recheck-matching', [DomainController::class, 'recheckMatching'])->middleware('throttle:10,1')->name('admin.domains.recheck-matching');
    Route::get('/admin/domains/imports', [DomainImportController::class, 'index'])->name('admin.domains.imports.index');
    Route::post('/admin/domains/import', [DomainImportController::class, 'store'])->middleware('throttle:10,1')->name('admin.domains.import');
    Route::get('/admin/domains/imports/{import}', [DomainImportController::class, 'show'])->name('admin.domains.imports.show');
    Route::delete('/admin/domains/imports/{import}', [DomainImportController::class, 'destroy'])->middleware('throttle:20,1')->name('admin.domains.imports.destroy');
    Route::patch('/admin/domains/{domain}', [DomainController::class, 'update'])->middleware('throttle:20,1')->name('admin.domains.update');
    Route::delete('/admin/domains/{domain}', [DomainController::class, 'destroy'])->middleware('throttle:20,1')->name('admin.domains.destroy');
    Route::get('/admin/domains/{domain}/connection', [DomainController::class, 'connection'])->name('admin.domains.connection');
    Route::post('/admin/domains/{domain}/retry', [DomainController::class, 'retry'])->middleware('throttle:20,1')->name('admin.domains.retry');
    Route::get('/admin/categories', [CategoryController::class, 'index'])->name('admin.categories.index');
    Route::post('/admin/categories', [CategoryController::class, 'store'])->name('admin.categories.store');
    Route::patch('/admin/categories/{category}', [CategoryController::class, 'update'])->name('admin.categories.update');
    Route::delete('/admin/categories/{category}', [CategoryController::class, 'destroy'])->middleware('throttle:10,1')->name('admin.categories.destroy');
    Route::get('/admin/groups', [GroupController::class, 'index'])->name('admin.groups.index');
    Route::post('/admin/groups', [GroupController::class, 'store'])->name('admin.groups.store');
    Route::patch('/admin/groups/{group}', [GroupController::class, 'update'])->name('admin.groups.update');
    Route::delete('/admin/groups/{group}', [GroupController::class, 'destroy'])->middleware('throttle:10,1')->name('admin.groups.destroy');
    Route::get('/admin/campaigns', [CampaignController::class, 'index'])->name('admin.campaigns.index');
    Route::post('/admin/campaigns', [CampaignController::class, 'store'])->middleware('throttle:10,1')->name('admin.campaigns.store');
    Route::post('/admin/campaigns/auto-retry-partial', [CampaignController::class, 'autoRetryPartial'])->middleware('throttle:10,1')->name('admin.campaigns.auto-retry-partial');
    Route::get('/admin/campaigns/live-state', [LiveStateController::class, 'campaigns'])->middleware('throttle:60,1,live-updates')->name('admin.campaigns.live-state');
    Route::get('/admin/campaigns/{campaign}/analysis', [CampaignController::class, 'analysis'])->name('admin.campaigns.analysis');
    Route::get('/admin/campaigns/{campaign}/analysis/links', [CampaignController::class, 'analysisLinks'])->middleware('throttle:60,1')->name('admin.campaigns.analysis.links');
    Route::get('/admin/campaigns/{campaign}/analysis/domains', [CampaignController::class, 'analysisDomains'])->middleware('throttle:60,1,live-updates')->name('admin.campaigns.analysis.domains');
    Route::get('/admin/campaigns/{campaign}/link-operations', [CampaignController::class, 'linkOperations'])->name('admin.campaigns.link-operations');
    Route::get('/admin/campaigns/{campaign}/link-operations/rows', [CampaignController::class, 'linkOperationsRows'])->middleware('throttle:60,1')->name('admin.campaigns.link-operations.rows');
    Route::post('/admin/campaigns/{campaign}/pause', [CampaignController::class, 'pause'])->middleware('throttle:20,1')->name('admin.campaigns.pause');
    Route::post('/admin/campaigns/{campaign}/resume', [CampaignController::class, 'resume'])->middleware('throttle:20,1')->name('admin.campaigns.resume');
    Route::post('/admin/campaigns/{campaign}/retry-failed', [CampaignController::class, 'retryFailed'])->middleware('throttle:10,1')->name('admin.campaigns.retry-failed');
    Route::post('/admin/campaigns/{campaign}/remove-domains', [CampaignController::class, 'removeDomains'])->middleware('throttle:10,1')->name('admin.campaigns.remove-domains');
    Route::post('/admin/campaigns/{campaign}/remove-links', [CampaignController::class, 'removeLinks'])->middleware('throttle:10,1')->name('admin.campaigns.remove-links');
    Route::post('/admin/campaigns/{campaign}/retry-link-removals', [CampaignController::class, 'retryLinkRemovals'])->middleware('throttle:10,1')->name('admin.campaigns.retry-link-removals');
    Route::post('/admin/campaigns/{campaign}/update-link', [CampaignController::class, 'updateLink'])->middleware('throttle:10,1')->name('admin.campaigns.update-link');
    Route::post('/admin/campaigns/{campaign}/retry-link-updates', [CampaignController::class, 'retryLinkUpdates'])->middleware('throttle:10,1')->name('admin.campaigns.retry-link-updates');
    Route::post('/admin/campaigns/{campaign}/retry-remote-delete', [CampaignController::class, 'retryRemoteDelete'])->middleware('throttle:10,1')->name('admin.campaigns.retry-remote-delete');
    Route::post('/admin/campaigns/{campaign}/domains/{campaignDomain}/retry-remote-delete', [CampaignController::class, 'retryDomainRemoteDelete'])->middleware('throttle:10,1')->name('admin.campaigns.domains.retry-remote-delete');
    Route::post('/admin/campaigns/{campaign}/domains/{campaignDomain}/force-abandon-remote-delete', [CampaignController::class, 'forceAbandonDomainRemoteDelete'])->middleware('throttle:10,1')->name('admin.campaigns.domains.force-abandon-remote-delete');
    Route::post('/admin/campaigns/{campaign}/domains/{campaignDomain}/force-abandon-link-operation', [CampaignController::class, 'forceAbandonLinkOperation'])->middleware('throttle:10,1')->name('admin.campaigns.domains.force-abandon-link-operation');
    Route::post('/admin/campaigns/{campaign}/cancel-remote-delete', [CampaignController::class, 'cancelRemoteDelete'])->middleware('throttle:10,1')->name('admin.campaigns.cancel-remote-delete');
    Route::get('/admin/campaigns/{campaign}', [CampaignController::class, 'show'])->name('admin.campaigns.show');
    Route::delete('/admin/campaigns/{campaign}', [CampaignController::class, 'destroy'])->middleware('throttle:20,1')->name('admin.campaigns.destroy');
    Route::get('/admin/campaign-domains', [CampaignDomainController::class, 'index'])->middleware('throttle:60,1')->name('admin.campaign-domains.index');
    Route::post('/admin/campaign-domains', [CampaignDomainController::class, 'store'])->middleware('throttle:20,1')->name('admin.campaign-domains.store');
    Route::get('/admin/campaign-domains/export', [CampaignDomainController::class, 'export'])->middleware('throttle:10,1')->name('admin.campaign-domains.export');
    Route::get('/admin/campaign-domains/transfer-options', [CampaignDomainController::class, 'transferOptions'])->middleware('throttle:60,1')->name('admin.campaign-domains.transfer-options');
    Route::post('/admin/campaign-domains/transfer-category', [CampaignDomainController::class, 'transferCategory'])->middleware('throttle:10,1')->name('admin.campaign-domains.transfer-category');
    Route::post('/admin/campaign-domains/transfer-group', [CampaignDomainController::class, 'transferGroup'])->middleware('throttle:10,1')->name('admin.campaign-domains.transfer-group');
    Route::post('/admin/campaign-domains/bulk-retry', [CampaignDomainController::class, 'bulkRetry'])->middleware('throttle:10,1')->name('admin.campaign-domains.bulk-retry');
    Route::post('/admin/campaign-domains/recheck-matching', [CampaignDomainController::class, 'recheckMatching'])->middleware('throttle:10,1')->name('admin.campaign-domains.recheck-matching');
    Route::post('/admin/campaign-domains/visibility', [CampaignDomainController::class, 'visibility'])->middleware('throttle:10,1')->name('admin.campaign-domains.visibility');
    Route::get('/admin/campaign-domains/imports', [CampaignDomainImportController::class, 'index'])->name('admin.campaign-domains.imports.index');
    Route::post('/admin/campaign-domains/import', [CampaignDomainImportController::class, 'store'])->middleware('throttle:10,1')->name('admin.campaign-domains.import');
    Route::get('/admin/campaign-domains/imports/{import}', [CampaignDomainImportController::class, 'show'])->name('admin.campaign-domains.imports.show');
    Route::delete('/admin/campaign-domains/imports/{import}', [CampaignDomainImportController::class, 'destroy'])->middleware('throttle:20,1')->name('admin.campaign-domains.imports.destroy');
    Route::patch('/admin/campaign-domains/{domain}', [CampaignDomainController::class, 'update'])->middleware('throttle:20,1')->name('admin.campaign-domains.update');
    Route::delete('/admin/campaign-domains/{domain}', [CampaignDomainController::class, 'destroy'])->middleware('throttle:20,1')->name('admin.campaign-domains.destroy');
    Route::get('/admin/campaign-domains/{domain}/connection', [CampaignDomainController::class, 'connection'])->name('admin.campaign-domains.connection');
    Route::post('/admin/campaign-domains/{domain}/retry', [CampaignDomainController::class, 'retry'])->middleware('throttle:20,1')->name('admin.campaign-domains.retry');
    Route::post('/admin/campaign-domains/{domain}/visibility', [CampaignDomainController::class, 'toggleVisibility'])->middleware('throttle:20,1')->name('admin.campaign-domains.visibility.toggle');
    Route::get('/admin/campaign-categories', [CampaignCategoryController::class, 'index'])->name('admin.campaign-categories.index');
    Route::post('/admin/campaign-categories', [CampaignCategoryController::class, 'store'])->name('admin.campaign-categories.store');
    Route::patch('/admin/campaign-categories/{category}', [CampaignCategoryController::class, 'update'])->name('admin.campaign-categories.update');
    Route::delete('/admin/campaign-categories/{category}', [CampaignCategoryController::class, 'destroy'])->middleware('throttle:10,1')->name('admin.campaign-categories.destroy');
    Route::get('/admin/campaign-groups', [CampaignGroupController::class, 'index'])->name('admin.campaign-groups.index');
    Route::post('/admin/campaign-groups', [CampaignGroupController::class, 'store'])->name('admin.campaign-groups.store');
    Route::patch('/admin/campaign-groups/{group}', [CampaignGroupController::class, 'update'])->name('admin.campaign-groups.update');
    Route::delete('/admin/campaign-groups/{group}', [CampaignGroupController::class, 'destroy'])->middleware('throttle:10,1')->name('admin.campaign-groups.destroy');
    Route::get('/admin/wp-batches', [WpBatchController::class, 'index'])->name('admin.wp-batches.index');
    Route::post('/admin/wp-batches', [WpBatchController::class, 'store'])->middleware('throttle:10,1')->name('admin.wp-batches.store');
    Route::post('/admin/wp-batches/auto-retry-partial', [WpBatchController::class, 'autoRetryPartial'])->middleware('throttle:10,1')->name('admin.wp-batches.auto-retry-partial');
    Route::get('/admin/wp-batches/live-state', [LiveStateController::class, 'wpBatches'])->middleware('throttle:60,1,live-updates')->name('admin.wp-batches.live-state');
    Route::get('/admin/wp-batches/{batch}/analysis', [WpBatchController::class, 'analysis'])->name('admin.wp-batches.analysis');
    Route::get('/admin/wp-batches/{batch}/analysis/links', [WpBatchController::class, 'analysisLinks'])->middleware('throttle:60,1')->name('admin.wp-batches.analysis.links');
    Route::get('/admin/wp-batches/{batch}/analysis/domains', [WpBatchController::class, 'analysisDomains'])->middleware('throttle:60,1,live-updates')->name('admin.wp-batches.analysis.domains');
    Route::get('/admin/wp-batches/{batch}/link-operations', [WpBatchController::class, 'linkOperations'])->name('admin.wp-batches.link-operations');
    Route::get('/admin/wp-batches/{batch}/link-operations/rows', [WpBatchController::class, 'linkOperationsRows'])->middleware('throttle:60,1')->name('admin.wp-batches.link-operations.rows');
    Route::post('/admin/wp-batches/{batch}/pause', [WpBatchController::class, 'pause'])->middleware('throttle:20,1')->name('admin.wp-batches.pause');
    Route::post('/admin/wp-batches/{batch}/resume', [WpBatchController::class, 'resume'])->middleware('throttle:20,1')->name('admin.wp-batches.resume');
    Route::post('/admin/wp-batches/{batch}/retry-failed', [WpBatchController::class, 'retryFailed'])->middleware('throttle:10,1')->name('admin.wp-batches.retry-failed');
    Route::post('/admin/wp-batches/{batch}/remove-domains', [WpBatchController::class, 'removeDomains'])->middleware('throttle:10,1')->name('admin.wp-batches.remove-domains');
    Route::post('/admin/wp-batches/{batch}/remove-links', [WpBatchController::class, 'removeLinks'])->middleware('throttle:10,1')->name('admin.wp-batches.remove-links');
    Route::post('/admin/wp-batches/{batch}/retry-link-removals', [WpBatchController::class, 'retryLinkRemovals'])->middleware('throttle:10,1')->name('admin.wp-batches.retry-link-removals');
    Route::post('/admin/wp-batches/{batch}/retry-remote-delete', [WpBatchController::class, 'retryRemoteDelete'])->middleware('throttle:10,1')->name('admin.wp-batches.retry-remote-delete');
    Route::post('/admin/wp-batches/{batch}/domains/{domain}/retry-remote-delete', [WpBatchController::class, 'retryDomainRemoteDelete'])->middleware('throttle:10,1')->name('admin.wp-batches.domains.retry-remote-delete');
    Route::post('/admin/wp-batches/{batch}/domains/{domain}/force-abandon-remote-delete', [WpBatchController::class, 'forceAbandonDomainRemoteDelete'])->middleware('throttle:10,1')->name('admin.wp-batches.domains.force-abandon-remote-delete');
    Route::post('/admin/wp-batches/{batch}/domains/{domain}/force-abandon-link-operation', [WpBatchController::class, 'forceAbandonLinkOperation'])->middleware('throttle:10,1')->name('admin.wp-batches.domains.force-abandon-link-operation');
    Route::post('/admin/wp-batches/{batch}/cancel-remote-delete', [WpBatchController::class, 'cancelRemoteDelete'])->middleware('throttle:10,1')->name('admin.wp-batches.cancel-remote-delete');
    Route::get('/admin/wp-batches/{batch}', [WpBatchController::class, 'show'])->name('admin.wp-batches.show');
    Route::delete('/admin/wp-batches/{batch}', [WpBatchController::class, 'destroy'])->middleware('throttle:20,1')->name('admin.wp-batches.destroy');
    Route::get('/admin/wp-domains', [WpDomainController::class, 'index'])->middleware('throttle:60,1')->name('admin.wp-domains.index');
    Route::post('/admin/wp-domains', [WpDomainController::class, 'store'])->middleware('throttle:20,1')->name('admin.wp-domains.store');
    Route::get('/admin/wp-domains/export', [WpDomainController::class, 'export'])->middleware('throttle:10,1')->name('admin.wp-domains.export');
    Route::get('/admin/wp-domains/transfer-options', [WpDomainController::class, 'transferOptions'])->middleware('throttle:60,1')->name('admin.wp-domains.transfer-options');
    Route::post('/admin/wp-domains/transfer-category', [WpDomainController::class, 'transferCategory'])->middleware('throttle:10,1')->name('admin.wp-domains.transfer-category');
    Route::post('/admin/wp-domains/transfer-group', [WpDomainController::class, 'transferGroup'])->middleware('throttle:10,1')->name('admin.wp-domains.transfer-group');
    Route::post('/admin/wp-domains/bulk-retry', [WpDomainController::class, 'bulkRetry'])->middleware('throttle:10,1')->name('admin.wp-domains.bulk-retry');
    Route::post('/admin/wp-domains/recheck-matching', [WpDomainController::class, 'recheckMatching'])->middleware('throttle:10,1')->name('admin.wp-domains.recheck-matching');
    Route::post('/admin/wp-domains/inspect', [WpDomainController::class, 'inspect'])->middleware('throttle:10,1')->name('admin.wp-domains.inspect');
    Route::post('/admin/wp-domains/bots-only', [WpDomainController::class, 'botsOnly'])->middleware('throttle:10,1')->name('admin.wp-domains.bots-only');
    Route::get('/admin/wp-domains/imports', [WpDomainImportController::class, 'index'])->name('admin.wp-domains.imports.index');
    Route::post('/admin/wp-domains/import', [WpDomainImportController::class, 'store'])->middleware('throttle:10,1')->name('admin.wp-domains.import');
    Route::get('/admin/wp-domains/imports/{import}', [WpDomainImportController::class, 'show'])->name('admin.wp-domains.imports.show');
    Route::delete('/admin/wp-domains/imports/{import}', [WpDomainImportController::class, 'destroy'])->middleware('throttle:20,1')->name('admin.wp-domains.imports.destroy');
    Route::patch('/admin/wp-domains/{domain}', [WpDomainController::class, 'update'])->middleware('throttle:20,1')->name('admin.wp-domains.update');
    Route::delete('/admin/wp-domains/{domain}', [WpDomainController::class, 'destroy'])->middleware('throttle:20,1')->name('admin.wp-domains.destroy');
    Route::get('/admin/wp-domains/{domain}/connection', [WpDomainController::class, 'connection'])->name('admin.wp-domains.connection');
    Route::post('/admin/wp-domains/{domain}/retry', [WpDomainController::class, 'retry'])->middleware('throttle:20,1')->name('admin.wp-domains.retry');
    Route::post('/admin/wp-domains/{domain}/inspect', [WpDomainController::class, 'toggleInspect'])->middleware('throttle:20,1')->name('admin.wp-domains.inspect.toggle');
    Route::post('/admin/wp-domains/{domain}/bots-only', [WpDomainController::class, 'toggleBotsOnly'])->middleware('throttle:20,1')->name('admin.wp-domains.bots-only.toggle');
    Route::get('/admin/wp-categories', [WpCategoryController::class, 'index'])->name('admin.wp-categories.index');
    Route::post('/admin/wp-categories', [WpCategoryController::class, 'store'])->name('admin.wp-categories.store');
    Route::patch('/admin/wp-categories/{category}', [WpCategoryController::class, 'update'])->name('admin.wp-categories.update');
    Route::delete('/admin/wp-categories/{category}', [WpCategoryController::class, 'destroy'])->middleware('throttle:10,1')->name('admin.wp-categories.destroy');
    Route::get('/admin/wp-groups', [WpGroupController::class, 'index'])->name('admin.wp-groups.index');
    Route::post('/admin/wp-groups', [WpGroupController::class, 'store'])->name('admin.wp-groups.store');
    Route::patch('/admin/wp-groups/{group}', [WpGroupController::class, 'update'])->name('admin.wp-groups.update');
    Route::delete('/admin/wp-groups/{group}', [WpGroupController::class, 'destroy'])->middleware('throttle:10,1')->name('admin.wp-groups.destroy');
    Route::get('/admin/webhook', [WebhookPageController::class, 'show'])->name('admin.webhook.show');
    Route::post('/admin/webhook/rotate', [WebhookPageController::class, 'rotate'])->middleware('throttle:10,1')->name('admin.webhook.rotate');
    Route::get('/admin/settings', [SettingsController::class, 'edit'])->name('admin.settings.edit');
    Route::put('/admin/settings', [SettingsController::class, 'update'])->middleware('throttle:10,1')->name('admin.settings.update');
    Route::get('/admin/profile', [ProfileController::class, 'edit'])->name('admin.profile.edit');
    Route::put('/admin/profile', [ProfileController::class, 'update'])->middleware('throttle:10,1')->name('admin.profile.update');
    Route::get('/admin/accounts', [AccountController::class, 'index'])->name('admin.accounts.index');
    Route::get('/admin/accounts/create', [AccountController::class, 'create'])->name('admin.accounts.create');
    Route::post('/admin/accounts', [AccountController::class, 'store'])->middleware('throttle:10,1')->name('admin.accounts.store');
    Route::get('/admin/accounts/{user}/edit', [AccountController::class, 'edit'])->name('admin.accounts.edit');
    Route::patch('/admin/accounts/{user}', [AccountController::class, 'update'])->middleware('throttle:10,1')->name('admin.accounts.update');
    Route::delete('/admin/accounts/{user}', [AccountController::class, 'destroy'])->middleware('throttle:10,1')->name('admin.accounts.destroy');
    Route::post('/admin/accounts/{user}/deactivate', [AccountController::class, 'deactivate'])->middleware('throttle:10,1')->name('admin.accounts.deactivate');
    Route::post('/admin/accounts/{user}/reactivate', [AccountController::class, 'reactivate'])->middleware('throttle:10,1')->name('admin.accounts.reactivate');
});
