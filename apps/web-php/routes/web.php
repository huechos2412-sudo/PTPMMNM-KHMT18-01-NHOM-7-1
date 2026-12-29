<?php

use App\Http\Controllers\AdminStatisticsController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\PasswordResetOtpController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\ChannelBlockController;
use App\Http\Controllers\ChannelController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\CommentReportController;
use App\Http\Controllers\ModerationController;
use App\Http\Controllers\ModerationHealthController;
use App\Http\Controllers\ModerationHistoryController;
use App\Http\Controllers\ModerationQueueController;
use App\Http\Controllers\ProfileSettingsController;
use App\Http\Controllers\StreamContentController;
use App\Http\Controllers\StreamController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/streams');

Route::get('/streams', [StreamController::class, 'index'])->name('streams.index');
Route::get('/channels/{streamer}', [ChannelController::class, 'show'])
    ->whereNumber('streamer')
    ->name('channels.show');
Route::get('/streams/{stream}', [StreamController::class, 'show'])->name('streams.show');
Route::get('/streams/{stream}/comments', [CommentController::class, 'poll'])
    ->middleware('throttle:120,1')
    ->name('streams.comments.poll');
Route::get('/streams/{stream}/comments/push-token', [StreamController::class, 'pushToken'])
    ->middleware('throttle:60,1')
    ->name('streams.comments.push-token');
Route::get('/moderation/health', [ModerationHealthController::class, 'show'])
    ->middleware('throttle:30,1')
    ->name('moderation.health');

Route::middleware('guest')->group(function (): void {
    Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store'])
        ->middleware('throttle:5,1');
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:login');
    Route::get('/forgot-password', [PasswordResetOtpController::class, 'create'])
        ->name('password.request');
    Route::post('/forgot-password', [PasswordResetOtpController::class, 'send'])
        ->middleware('throttle:5,1')
        ->name('password.email');
    Route::get('/reset-password', [PasswordResetOtpController::class, 'edit'])
        ->name('password.reset');
    Route::post('/reset-password', [PasswordResetOtpController::class, 'update'])
        ->middleware('throttle:10,1')
        ->name('password.update');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::get('/settings/profile', [ProfileSettingsController::class, 'edit'])->name('profile.edit');
    Route::put('/settings/profile', [ProfileSettingsController::class, 'update'])->name('profile.update');
    Route::put('/settings/profile/password', [ProfileSettingsController::class, 'updatePassword'])->name('profile.password.update');
    Route::post('/channels/{streamer}/subscribe', [ChannelController::class, 'subscribe'])
        ->whereNumber('streamer')
        ->name('channels.subscribe');
    Route::delete('/channels/{streamer}/subscribe', [ChannelController::class, 'unsubscribe'])
        ->whereNumber('streamer')
        ->name('channels.unsubscribe');
    Route::get('/channels/{streamer}/blocked-users', [ChannelBlockController::class, 'index'])
        ->whereNumber('streamer')
        ->name('channels.blocks.index');
    Route::post('/channels/{streamer}/blocked-users', [ChannelBlockController::class, 'store'])
        ->whereNumber('streamer')
        ->name('channels.blocks.store');
    Route::delete('/channels/{streamer}/blocked-users/{blockedUser}', [ChannelBlockController::class, 'destroy'])
        ->whereNumber('streamer')
        ->whereNumber('blockedUser')
        ->name('channels.blocks.destroy');
    Route::get('/moderation', [ModerationQueueController::class, 'index'])->name('moderation.index');
    Route::get('/moderation/comments/{comment}/history', [ModerationHistoryController::class, 'show'])
        ->name('moderation.comments.history');
    Route::get('/admin/statistics', [AdminStatisticsController::class, 'index'])->name('admin.statistics');
    Route::get('/admin/reports', [CommentReportController::class, 'index'])->name('admin.reports.index');
    Route::get('/admin/blocked-users', [ChannelBlockController::class, 'adminIndex'])->name('admin.blocks.index');
    Route::delete('/admin/blocked-users/{block}', [ChannelBlockController::class, 'adminDestroy'])
        ->whereNumber('block')
        ->name('admin.blocks.destroy');
    Route::post('/streams/{stream}/comments', [CommentController::class, 'store'])
        ->middleware('throttle:comment-write')
        ->name('streams.comments.store');
    Route::post('/streams/{stream}/comments/{comment}/report', [CommentReportController::class, 'store'])
        ->middleware('throttle:15,1')
        ->name('streams.comments.report');
    Route::get('/my/streams/create', [StreamController::class, 'create'])->name('streams.create');
    Route::post('/my/streams', [StreamController::class, 'store'])->name('streams.store');
    Route::get('/my/streams/{stream}/edit', [StreamController::class, 'edit'])->name('streams.edit');
    Route::put('/my/streams/{stream}', [StreamController::class, 'update'])->name('streams.update');
    Route::patch('/streams/{stream}/threshold', [StreamController::class, 'updateThreshold'])
        ->name('streams.threshold.update');
    Route::patch('/my/streams/{stream}/end', [StreamController::class, 'end'])->name('streams.end');
    Route::patch('/streams/{stream}/hide', [StreamContentController::class, 'hide'])->name('streams.hide');
    Route::patch('/streams/{stream}/publish', [StreamContentController::class, 'restore'])->name('streams.publish');
    Route::delete('/streams/{stream}', [StreamContentController::class, 'destroy'])->name('streams.destroy');
    Route::patch('/moderation/comments/{comment}/{action}', [ModerationController::class, 'update'])
        ->whereIn('action', ['approve', 'hide', 'restore'])
        ->name('moderation.comments.update');
    Route::patch('/streams/{stream}/comments/{comment}/hide', [ModerationController::class, 'hideComment'])
        ->name('streams.comments.hide');
    Route::delete('/streams/{stream}/comments/{comment}', [ModerationController::class, 'deleteComment'])
        ->name('streams.comments.destroy');
});
