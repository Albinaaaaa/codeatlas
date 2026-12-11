<?php

use App\ProjectSources\RepositoryUploadStaging;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('repository-uploads:prune', function (RepositoryUploadStaging $staging) {
    $this->info('Expired sessions removed: '.$staging->prune());
})->purpose('Remove up to 50 expired private upload sessions');
