<?php

namespace App\Providers;

use App\Models\QualityFormDownloadRequest;
use App\Services\QualityFormStorage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Facades\View;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(QualityFormStorage::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        View::composer('layouts.sections.menu.*', function ($view): void {
            $isAdministrator = Auth::user()?->isQamsAdministrator() ?? false;
            $view->with('pendingDownloadRequestCount', $isAdministrator
                ? QualityFormDownloadRequest::where('status', 'pending')->count()
                : 0);
        });

        View::composer('layouts.sections.navbar.navbar-partial', function ($view): void {
            $isAdministrator = Auth::user()?->isQamsAdministrator() ?? false;
            $user = Auth::user();
            $userDownloadUpdates = $user && ! $isAdministrator
                ? QualityFormDownloadRequest::with('document')
                    ->where('user_id', $user->id)
                    ->whereIn('status', ['approved', 'declined'])
                    ->latest('reviewed_at')
                    ->limit(5)
                    ->get()
                : collect();

            $view->with('pendingDownloadRequestCount', $isAdministrator
                ? QualityFormDownloadRequest::where('status', 'pending')->count()
                : 0);
            $view->with('userDownloadUpdates', $userDownloadUpdates);
            $view->with('pendingDownloadRequests', $isAdministrator
                ? QualityFormDownloadRequest::with(['requester', 'document'])
                    ->where('status', 'pending')
                    ->latest()
                    ->limit(5)
                    ->get()
                : collect());
        });
    }
}
