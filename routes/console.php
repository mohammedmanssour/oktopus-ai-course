<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Modules\Ai\Models\ContextStep;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The rows of the context inspector stay for inspector.keep_days (ADR 0018). model:prune finds only the models of
// app/Models without --model, so each prunable model of a module is named here.
Schedule::command('model:prune', ['--model' => [ContextStep::class]])->daily();

// A stored conversation stays for support.conversations.retention_days after its last turn (ADR 0027).
Schedule::command('support:conversations:prune')->daily();

// The search answers from the old chunks of a changed article until its ingestion ends (ADR 0040). The command writes a
// warning for each article that waits longer than support.articles.chunks.max_stale_minutes. It makes no paid request.
Schedule::command('support:articles:status')->everyTenMinutes();
