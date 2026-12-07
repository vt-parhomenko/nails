<?php

use App\Modules\Ai\Http\Controllers\AiEvalController;
use App\Modules\Ai\Http\Middleware\EvalAccess;
use Illuminate\Support\Facades\Route;

/*
 * Службові маршрути середовища eval (арх. 8.10; задача 1.5.7): bootstrap/app.php підключає цей файл лише за
 * APP_ENV=eval, EvalAccess перевіряє це ще раз і вимагає X-Eval-Token. На staging і продакшні їх немає.
 */

Route::prefix('internal/ai-eval')->middleware(EvalAccess::class)->group(function (): void {
    Route::post('run', [AiEvalController::class, 'run']);
    Route::get('preflight', [AiEvalController::class, 'preflight']);
});
