<?php

use Illuminate\Support\Facades\Route;

Route::get('/', [\App\Http\Controllers\HomeController::class, 'index'])->name('beranda');

Route::get('/dashboard', function () {
    $destinations = [
        'dispatcher' => '/dispatcher/laporan',
        'responder' => '/responder/tugas',
        'admin' => '/dispatcher/laporan',
    ];

    $target = $destinations[auth()->user()->role] ?? null;

    abort_if($target === null, 403, 'Peran akun ini belum memiliki halaman tujuan.');

    return redirect($target);
})->middleware('auth');

// Pelaporan warga (tanpa login).
Route::get('/lapor', [\App\Http\Controllers\IncidentReportController::class, 'create'])
    ->name('lapor.create');
Route::post('/lapor', [\App\Http\Controllers\IncidentReportController::class, 'store'])
    ->middleware('throttle:20,1')
    ->name('lapor.store');
Route::get('/lapor/{reference}', [\App\Http\Controllers\IncidentReportController::class, 'show'])
    ->where('reference', '[A-Z0-9]{10}')
    ->middleware('throttle:30,1')
    ->name('lapor.show');

// Dashboard dispatcher.
Route::get('/dispatcher/laporan', [\App\Http\Controllers\DispatcherIncidentController::class, 'index'])
    ->middleware(['auth', \App\Http\Middleware\EnsureUserHasRole::class.':dispatcher,admin'])
    ->name('dispatcher.laporan');

// Detail laporan untuk staf (hak akses per peran diperiksa di controller).
Route::middleware(['auth', \App\Http\Middleware\EnsureUserHasRole::class.':dispatcher,admin,responder'])
    ->prefix('staf')
    ->group(function () {
        Route::get('/laporan/{id}', [\App\Http\Controllers\StaffIncidentController::class, 'show'])
            ->whereNumber('id')->name('staf.laporan.show');
        Route::post('/laporan/{id}/status', [\App\Http\Controllers\StaffIncidentController::class, 'updateStatus'])
            ->whereNumber('id')->name('staf.laporan.status');
        Route::post('/laporan/{id}/instansi', [\App\Http\Controllers\StaffIncidentController::class, 'assignAgency'])
            ->whereNumber('id')->name('staf.laporan.instansi');
        Route::post('/laporan/{id}/saran', [\App\Http\Controllers\StaffIncidentController::class, 'applySuggestions'])
            ->whereNumber('id')->name('staf.laporan.saran');
        Route::post('/laporan/{id}/tanda', [\App\Http\Controllers\StaffIncidentController::class, 'flag'])
            ->whereNumber('id')->name('staf.laporan.tanda');
        Route::post('/laporan/{id}/tanda/hapus', [\App\Http\Controllers\StaffIncidentController::class, 'clearFlag'])
            ->whereNumber('id')->name('staf.laporan.tanda.hapus');
        Route::post('/laporan/{id}/tim/berangkat', [\App\Http\Controllers\IncidentTeamController::class, 'depart'])
            ->whereNumber('id')->name('staf.tim.berangkat');
        Route::post('/laporan/{id}/tim/{team}/tiba', [\App\Http\Controllers\IncidentTeamController::class, 'arrive'])
            ->whereNumber(['id', 'team'])->name('staf.tim.tiba');
        Route::post('/laporan/{id}/tim/{team}/batal', [\App\Http\Controllers\IncidentTeamController::class, 'cancel'])
            ->whereNumber(['id', 'team'])->name('staf.tim.batal');
    });

Route::get('/dispatcher/laporan/ringkasan', [\App\Http\Controllers\DispatcherIncidentController::class, 'summary'])
    ->middleware(['auth', \App\Http\Middleware\EnsureUserHasRole::class.':dispatcher,admin'])
    ->name('dispatcher.ringkasan');

// Daftar tugas responder.
Route::get('/responder/tugas', [\App\Http\Controllers\ResponderTaskController::class, 'index'])
    ->middleware(['auth', \App\Http\Middleware\EnsureUserHasRole::class.':responder'])
    ->name('responder.tugas');

// Jalur SOS satu ketukan (tanpa login).
Route::get('/sos', [\App\Http\Controllers\SosController::class, 'create'])->name('sos.create');
Route::post('/sos', [\App\Http\Controllers\SosController::class, 'store'])
    ->middleware('throttle:10,1')->name('sos.store');
Route::get('/sos/terkirim/{reference}', [\App\Http\Controllers\SosController::class, 'sent'])
    ->where('reference', '[A-Z0-9]{10}')->middleware('throttle:30,1')->name('sos.sent');
Route::post('/sos/terkirim/{reference}', [\App\Http\Controllers\SosController::class, 'addDetails'])
    ->where('reference', '[A-Z0-9]{10}')->middleware('throttle:10,1')->name('sos.tambahan');

// Statistik untuk dispatcher dan admin.
Route::get('/statistik', [\App\Http\Controllers\StatisticsController::class, 'index'])
    ->middleware(['auth', \App\Http\Middleware\EnsureUserHasRole::class.':dispatcher,admin'])
    ->name('statistik');

// Halaman umum.
Route::view('/privasi', 'privasi')->name('privasi');
Route::post('/cek-status', [\App\Http\Controllers\HomeController::class, 'checkStatus'])
    ->middleware('throttle:20,1')->name('status.cek');
