<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Support\Actions\ImportHelpArticles;
use Modules\Support\HelpArticles\HelpArticleFile;

/**
 * The help articles of a development database, from the files of the Support module. A deploy runs the command
 * support:articles:import for the same work. A second run writes nothing.
 */
class HelpArticleSeeder extends Seeder
{
    public function run(): void
    {
        ImportHelpArticles::make()->handle(module_path('Support', HelpArticleFile::Directory));
    }
}
