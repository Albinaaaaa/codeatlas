<?php

use App\Http\Controllers\AskCodeAtlas\AskPageController;
use App\Http\Controllers\AskCodeAtlas\RepositoryQuestionController;
use App\Http\Controllers\GitHubAuthorizationController;
use App\Http\Controllers\LocalDirectoryBrowserController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\LocalProjectSourceController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectRevisionController;
use App\Http\Controllers\ProjectScanController;
use App\Http\Controllers\RepositoryUploadController;
use App\Http\Controllers\Research\AiEvaluationController;
use App\Http\Controllers\Research\DatasetController;
use App\Http\Controllers\Research\EvaluationController;
use App\Http\Controllers\Research\EvidenceController;
use App\Http\Controllers\Research\ExperimentController;
use App\Http\Controllers\Research\ResultsController;
use App\Http\Controllers\RetryProjectIndexingController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

Route::patch('locale', [LocaleController::class, 'update'])
    ->name('locale.update');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');

    Route::post('projects/{project}/github/authorize', [GitHubAuthorizationController::class, 'start'])
        ->middleware(['can:update,project', 'throttle:10,1'])->name('projects.github.start');
    Route::post('projects/{project}/indexing/retry', RetryProjectIndexingController::class)
        ->middleware('throttle:10,1,indexing-retry')->name('projects.indexing.retry');
    Route::get('github/callback', [GitHubAuthorizationController::class, 'callback'])->name('github.callback');
    Route::prefix('projects/{project}/github')->middleware(['can:update,project', 'throttle:30,1,github-selection'])
        ->controller(GitHubAuthorizationController::class)->group(function () {
            Route::post('{operation}', 'select')->whereIn('operation', ['repositories', 'branches', 'confirm']);
            Route::post('sync/authorize', 'start')->name('projects.github.sync.authorize');
            Route::post('sync', 'import')->middleware('throttle:5,1,github-import')->name('projects.github.sync');
            Route::post('import', 'import')->middleware('throttle:5,1,github-import');
            Route::delete('source/{run}', 'disconnect')->whereNumber('run');
            Route::delete('selection', 'cancel');
        });

    Route::prefix('projects/{project}/uploads')->middleware('can:update,project')
        ->controller(RepositoryUploadController::class)->group(function () {
            Route::post('/', 'store');
            Route::get('{upload}', 'show')->whereNumber('upload');
            Route::post('{upload}/files', 'files')->whereNumber('upload');
            Route::post('{upload}/complete', 'complete')->whereNumber('upload');
            Route::post('{upload}/publish', 'publish')->whereNumber('upload');
            Route::delete('{upload}', 'cancel')->whereNumber('upload');
        });

    Route::resource('projects', ProjectController::class)
        ->only(['index', 'create', 'store', 'show']);

    Route::get('projects/{project}/revisions', [ProjectRevisionController::class, 'index'])->name('projects.revisions.index');
    Route::prefix('projects/{project}/revisions/{revision}')->name('projects.revisions.')->scopeBindings()->where([
        'revision' => '[1-9][0-9]{0,17}',
    ])->group(function () {
        Route::get('/', [ProjectController::class, 'show'])->name('show');
        Route::get('attempts', [ProjectRevisionController::class, 'attempts'])->name('attempts');
        Route::get('ask', AskPageController::class)->name('ask');
        Route::get('ask/history', [RepositoryQuestionController::class, 'index'])->name('ask.history');
        Route::post('ask', [RepositoryQuestionController::class, 'store'])->name('ask.store');
        Route::get('ask/{question:public_id}', [RepositoryQuestionController::class, 'historicalQuestion'])->name('ask.show');
    });

    Route::prefix('projects/{project}/ask')->name('projects.ask.')->group(function () {
        Route::get('/', AskPageController::class)->name('page');
        Route::get('history', [RepositoryQuestionController::class, 'index'])->name('history');
        Route::post('/', [RepositoryQuestionController::class, 'store'])->name('store');
        Route::get('{question:public_id}', [RepositoryQuestionController::class, 'show'])->name('show');
    });

    Route::post('projects/{project}/scan', ProjectScanController::class)
        ->name('projects.scan');

    Route::delete('projects/{project}/sources/uploaded', [RepositoryUploadController::class, 'disconnect'])
        ->middleware('can:update,project');

    Route::prefix('projects/{project}/research/datasets')->name('projects.research.datasets.')->group(function () {
        Route::get('/', [DatasetController::class, 'index'])->name('index');
        Route::post('/', [DatasetController::class, 'store'])->name('store');
        Route::get('{dataset}', [DatasetController::class, 'show'])->name('show');
        Route::post('{dataset}/questions', [DatasetController::class, 'addQuestion'])->name('addQuestion');
        Route::patch('{dataset}/questions/{question}', [DatasetController::class, 'updateQuestion'])->whereNumber('question')->name('updateQuestion');
        Route::post('{dataset}/questions/{question}/verify', [DatasetController::class, 'verify'])->whereNumber('question')->name('verify');
        Route::post('{dataset}/validate', [DatasetController::class, 'validateDataset'])->name('validate');
        Route::post('{dataset}/freeze', [DatasetController::class, 'freeze'])->name('freeze');
        Route::get('{dataset}/questions/{question}/evidence/{evidence}', EvidenceController::class)
            ->whereNumber(['question', 'evidence'])->name('evidence');
    });

    Route::prefix('projects/{project}/research/experiments')->name('projects.research.experiments.')->group(function () {
        Route::get('/', [ExperimentController::class, 'index'])->name('index');
        Route::post('/', [ExperimentController::class, 'store'])->name('store');
        Route::get('{experiment}', [ExperimentController::class, 'show'])->name('show');
        Route::post('{experiment}/start', [ExperimentController::class, 'start'])->name('start');
        Route::post('{experiment}/resume', [ExperimentController::class, 'resume'])->name('resume');
        Route::get('{experiment}/evaluation', [EvaluationController::class, 'show'])->name('evaluation');
        Route::post('{experiment}/evaluation', [EvaluationController::class, 'store'])->name('evaluation.store');
        Route::get('{experiment}/ai-evaluation', [AiEvaluationController::class, 'index'])->name('ai.index');
        Route::post('{experiment}/ai-evaluation', [AiEvaluationController::class, 'start'])->name('ai.start');
        Route::post('{experiment}/ai-evaluation/{run}/pause', [AiEvaluationController::class, 'pause'])->name('ai.pause');
        Route::post('{experiment}/ai-evaluation/{run}/resume', [AiEvaluationController::class, 'resume'])->name('ai.resume');
        Route::post('{experiment}/ai-evaluation/{run}/sample', [AiEvaluationController::class, 'sample'])->name('ai.sample');
        Route::post('{experiment}/ai-evaluation/{run}/reviews/{item}', [AiEvaluationController::class, 'review'])->name('ai.review');
        Route::post('{experiment}/ai-evaluation/{run}/grades/{item}', [AiEvaluationController::class, 'storeAssisted'])->name('ai.assisted.store');
        Route::get('{experiment}/ai-evaluation/{run}/export', [AiEvaluationController::class, 'export'])->name('ai.export');
        Route::get('{experiment}/results', [ResultsController::class, 'show'])->name('results');
        Route::post('{experiment}/exports', [ResultsController::class, 'export'])->name('exports.store');
        Route::get('{experiment}/exports/{bundle}/{file}', [ResultsController::class, 'download'])
            ->where('file', '[A-Za-z0-9.]+')->name('exports.download');
    });

    Route::get('projects/{project}/sources/local/directories', LocalDirectoryBrowserController::class)
        ->name('projects.sources.local.directories');
    Route::put('projects/{project}/sources/local', [LocalProjectSourceController::class, 'update'])
        ->name('projects.sources.local.update');
    Route::delete('projects/{project}/sources/local', [LocalProjectSourceController::class, 'destroy'])
        ->name('projects.sources.local.destroy');
});

require __DIR__.'/settings.php';
