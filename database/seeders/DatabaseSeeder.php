<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * The data of a development database: the setup data, then the demo data.
 */
class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            InstallSeeder::class,
            DemoSeeder::class,
            SupportRequestSeeder::class,
        ]);
    }
}
