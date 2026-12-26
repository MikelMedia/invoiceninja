<?php

use App\MikelMedia\Http\Controllers\MikelApiController;
use App\MikelMedia\Http\Controllers\MikelControlCenterController;
use Illuminate\Support\Facades\Route;

// REST API + TwentyCRM Webhook endpoints
Route::prefix('api/v1/mikel')->middleware('api')->group(function () {
    Route::get('/catalog', [MikelApiController::class, 'catalog']);
    Route::post('/proposals/from-notes', [MikelApiController::class, 'proposalFromNotes']);
    Route::post('/bridges/calcom', [MikelApiController::class, 'calcomWebhook']);
    Route::post('/bridges/yogurt', [MikelApiController::class, 'yogurtBridge']);
    Route::post('/bridges/pitchseal', [MikelApiController::class, 'pitchsealWebhook']);
    Route::get('/approvals', [MikelApiController::class, 'listApprovals']);
    Route::post('/approvals/{approval}/approve', [MikelApiController::class, 'approve']);
    Route::post('/approvals/{approval}/reject', [MikelApiController::class, 'reject']);
    Route::get('/payment-plans', [MikelApiController::class, 'listPaymentPlans']);
    Route::post('/payment-plans', [MikelApiController::class, 'createPaymentPlan']);
    Route::post('/payment-plans/installments/{installment}/pay', [MikelApiController::class, 'markInstallmentPaid']);
    Route::get('/split-bills', [MikelApiController::class, 'listSplitBills']);
    Route::post('/split-bills', [MikelApiController::class, 'createSplitBill']);
    Route::get('/retainers', [MikelApiController::class, 'listRetainers']);
    Route::post('/retainers', [MikelApiController::class, 'upsertRetainer']);
    Route::post('/onboarding/trigger', [MikelApiController::class, 'triggerOnboarding']);
    Route::post('/projects/closeout', [MikelApiController::class, 'projectCloseout']);
});

// Mikel Media Cyberpunk Control Center UI
Route::prefix('mikel')->middleware('web')->name('mikel.')->group(function () {
    Route::get('/login', [MikelControlCenterController::class, 'showLogin'])->name('login');
    Route::post('/login', [MikelControlCenterController::class, 'authenticate'])->name('login.submit');
    Route::post('/logout', [MikelControlCenterController::class, 'logout'])->name('logout');
    Route::get('/', [MikelControlCenterController::class, 'index'])->name('dashboard');
    Route::post('/seed-catalog', [MikelControlCenterController::class, 'seedCatalog'])->name('seed_catalog');
    Route::post('/proposals/generate', [MikelControlCenterController::class, 'generateProposal'])->name('proposals.generate');
    Route::post('/approvals/{approval}/approve', [MikelControlCenterController::class, 'approve'])->name('approvals.approve');
    Route::post('/approvals/{approval}/publish-pitchseal', [MikelControlCenterController::class, 'publishPitchSeal'])->name('approvals.pitchseal');
    Route::post('/approvals/{approval}/reject', [MikelControlCenterController::class, 'reject'])->name('approvals.reject');
    Route::post('/payment-plans', [MikelControlCenterController::class, 'storePaymentPlan'])->name('plans.store');
    Route::post('/payment-plans/installments/{installment}/pay', [MikelControlCenterController::class, 'payInstallment'])->name('plans.pay');
    Route::post('/split-bills', [MikelControlCenterController::class, 'storeSplitBill'])->name('splits.store');
    Route::post('/retainers', [MikelControlCenterController::class, 'upsertRetainer'])->name('retainers.upsert');
    Route::post('/onboarding/trigger', [MikelControlCenterController::class, 'triggerOnboarding'])->name('onboarding.trigger');
    Route::post('/projects/closeout', [MikelControlCenterController::class, 'projectCloseout'])->name('projects.closeout');
});
