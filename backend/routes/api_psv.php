<?php

use App\Http\Controllers\Api\V1\Psv\PsvController;
use App\Http\Controllers\Api\V1\Psv\PsvLearnerController;
use Illuminate\Support\Facades\Route;

/* PSV (buses, minibuses, ZRs). Included inside the authenticated group of routes/api.php, under /api/v1. */

// Rider app — only while Settings → App features → PSV is on.
Route::get('psv/routes', [PsvController::class, 'routes'])->middleware('throttle:60,1,get-psv-routes');
Route::get('psv/routes/{psvRoute}', [PsvController::class, 'show'])->middleware('throttle:120,1,get-psv-route');
Route::post('psv/plan', [PsvController::class, 'plan'])->middleware('throttle:40,1,post-psv-plan');

// Driver app — route learner, for route mappers only.
Route::get('psv/learner', [PsvLearnerController::class, 'status']);
Route::post('psv/learner/recordings', [PsvLearnerController::class, 'start'])->middleware('throttle:20,1,post-psv-recordings');
Route::post('psv/learner/recordings/{recording}/points', [PsvLearnerController::class, 'points'])->middleware('throttle:120,1,post-psv-points');
Route::post('psv/learner/recordings/{recording}/stops', [PsvLearnerController::class, 'stop']);
Route::delete('psv/learner/recordings/{recording}/stops/last', [PsvLearnerController::class, 'undoStop']);
Route::post('psv/learner/recordings/{recording}/finish', [PsvLearnerController::class, 'finish']);
Route::post('psv/learner/recordings/{recording}/discard', [PsvLearnerController::class, 'discard']);
