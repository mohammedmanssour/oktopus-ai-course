<?php

namespace Modules\Support\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;
use Modules\Support\Actions\LoadConversation;
use Modules\Support\Models\StoredConversation;
use Modules\Users\Data\CredentialData;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * Each route with `{conversation}` reads the conversation for the user and the app of the credential
     * (LoadConversation::find(), ADR 0027). A conversation of a different user, of the other app, a deleted one, and
     * an unknown id each give the same 404. ConversationsControllerTest sends the four cases to each of these routes.
     */
    public function boot(): void
    {
        Route::bind('conversation', function (string $id): StoredConversation {
            $credential = request()->credential();
            abort_unless($credential instanceof CredentialData, 404);

            return LoadConversation::make()->find($credential->user, $credential->channel, $id);
        });

        parent::boot();
    }

    /**
     * Define the routes for the application.
     */
    public function map(): void
    {
        $this->mapApiRoutes();
        $this->mapAdminApiRoutes();
        $this->mapDriverApiRoutes();
    }

    /**
     * Define the user app's "api" routes, under /api.
     */
    protected function mapApiRoutes(): void
    {
        Route::middleware('api')->prefix('api')->group(module_path('Support', 'routes/api.php'));
    }

    /**
     * Define the admin panel's "api" routes, under /api/admin.
     */
    protected function mapAdminApiRoutes(): void
    {
        Route::middleware('api')
            ->prefix('api/admin')
            ->name('admin.')
            ->group(module_path('Support', 'routes/admin.api.php'));
    }

    /**
     * Define the driver app's "api" routes, under /api/driver.
     */
    protected function mapDriverApiRoutes(): void
    {
        Route::middleware('api')
            ->prefix('api/driver')
            ->name('driver.')
            ->group(module_path('Support', 'routes/driver.api.php'));
    }
}
