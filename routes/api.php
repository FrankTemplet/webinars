<?php

use App\Http\Controllers\Api\AttendeeController;
use App\Http\Controllers\Api\StatsController;
use App\Http\Controllers\Api\SubmissionController;
use App\Http\Controllers\Api\WebinarController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API pública — consumida por templet_operator
|--------------------------------------------------------------------------
|
| Autenticación por API key en el header X-Api-Key. Documentación Swagger
| disponible en /api/documentation. Leer pide cualquier llave; crear y
| editar webinars pide una llave con permiso de escritura (`api.write`),
| que siempre está atada a un cliente.
|
*/

Route::prefix('v1')
    ->middleware(['api.key', 'throttle:120,1'])
    ->group(function () {
        Route::get('submissions', [SubmissionController::class, 'index']);
        Route::get('submissions/{id}', [SubmissionController::class, 'show'])->whereNumber('id');

        Route::get('attendees', [AttendeeController::class, 'index']);

        Route::get('stats', [StatsController::class, 'index']);
        Route::get('stats/utm', [StatsController::class, 'utm']);
        Route::get('stats/timeseries', [StatsController::class, 'timeseries']);
        Route::get('stats/domains', [StatsController::class, 'domains']);

        Route::get('webinars', [WebinarController::class, 'index']);
        Route::get('webinars/{id}', [WebinarController::class, 'show'])->whereNumber('id');

        Route::middleware('api.write')->group(function () {
            $image = implode('|', array_keys(WebinarController::IMAGES));

            Route::post('webinars', [WebinarController::class, 'store']);
            Route::patch('webinars/{id}', [WebinarController::class, 'update'])->whereNumber('id');
            Route::post('webinars/{id}/images/{field}', [WebinarController::class, 'storeImage'])
                ->whereNumber('id')->where('field', $image);
            Route::delete('webinars/{id}/images/{field}', [WebinarController::class, 'destroyImage'])
                ->whereNumber('id')->where('field', $image);
        });
    });
