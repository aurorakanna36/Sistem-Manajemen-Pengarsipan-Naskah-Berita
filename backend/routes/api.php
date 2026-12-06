<?php

use App\Http\Controllers\Api\AdminReviewController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\GuestController;
use App\Http\Controllers\Api\KontributorController;
use App\Http\Controllers\Api\PublicBeritaController;
use App\Http\Controllers\Api\WilayahController;
use Illuminate\Support\Facades\Route;

Route::get('/public/berita', [PublicBeritaController::class, 'index']);

Route::prefix('wilayah')->group(function () {
    Route::get('/provinces', [WilayahController::class, 'provinces']);
    Route::get('/regencies/{provinceId}', [WilayahController::class, 'regencies']);
    Route::get('/districts/{regencyId}', [WilayahController::class, 'districts']);
});

Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/register-kontributor', [AuthController::class, 'register']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });
});

Route::post('/guest/kirim-naskah', [GuestController::class, 'store']);
Route::post('/guest/media', [GuestController::class, 'uploadMedia']);

Route::middleware('auth:sanctum')->group(function () {
    Route::prefix('kontributor')->middleware('kontributor.verified')->group(function () {
        Route::get('/dashboard', [KontributorController::class, 'dashboard']);
        Route::get('/kategoris', [KontributorController::class, 'kategoris']);
        Route::get('/naskah', [KontributorController::class, 'indexNaskah']);
        Route::get('/naskah/{id}', [KontributorController::class, 'showNaskah']);
        Route::post('/naskah', [KontributorController::class, 'storeNaskah']);
        Route::post('/media', [KontributorController::class, 'uploadMedia']);
        Route::get('/notifikasi', [KontributorController::class, 'notifikasi']);
        Route::post('/notifikasi/read-all', [KontributorController::class, 'markAllNotifikasiRead']);
        Route::post('/notifikasi/{id}/read', [KontributorController::class, 'markNotifikasiRead']);
    });

    Route::prefix('admin')->middleware('role.admin')->group(function () {
        Route::get('/dashboard', [AdminReviewController::class, 'dashboard']);

        Route::get('/naskahs', [AdminReviewController::class, 'index']);
        Route::get('/naskahs/{id}', [AdminReviewController::class, 'show']);
        Route::post('/naskahs/{id}/decide', [AdminReviewController::class, 'decide']);
        Route::post('/naskahs/{id}/publish', [AdminReviewController::class, 'publish']);

        Route::get('/users', [AdminUserController::class, 'index']);
        Route::post('/users/{id}/verify', [AdminUserController::class, 'verify']);
        Route::delete('/users/{id}', [AdminUserController::class, 'destroy']);
        Route::get('/kontributor/{id}', [AdminUserController::class, 'showKontributor']);
        Route::get('/kontributor/{id}/download-document', [AdminUserController::class, 'downloadDocument']);

        Route::get('/admins', [AdminUserController::class, 'listAdmins']);
        Route::post('/admins', [AdminUserController::class, 'storeAdmin']);
        Route::put('/admins/{id}', [AdminUserController::class, 'updateAdmin']);
        Route::delete('/admins/{id}', [AdminUserController::class, 'destroyAdmin']);
    });
});
