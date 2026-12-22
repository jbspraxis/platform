<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The live web PHP has no fileinfo extension: a stand-in for finfo (App\Support\Polyfill\Finfo) keeps file
        // type checks, uploads and storage working everywhere; App\Support\FilesystemManager stays as a second guard
        if (! extension_loaded('fileinfo')) {
            require_once app_path('Support/Polyfill/fileinfo.php');
        }
        $this->app->singleton('filesystem', fn ($app) => new \App\Support\FilesystemManager($app));

        // A database restart lasts seconds: wait for it instead of failing the page (App\Support\Database\RetriesConnecting)
        $this->app->bind('db.connector.mysql', \App\Support\Database\RetryingMySqlConnector::class);
        $this->app->bind('db.connector.mariadb', \App\Support\Database\RetryingMariaDbConnector::class);

        // Every flash message becomes a toast in the corner, on a Livewire update as well as on a page load
        // (App\Support\Flash\Toasts, resources/views/components/flash.blade.php). Registered here, not in boot():
        // Livewire wires its component hooks once, when its own provider boots (ComponentHookRegistry::boot), which is
        // before this provider's boot(). Registered there, a fresh process (every live request) never ran the hook, so
        // an action's confirmation stayed in the session until the next page; tests only passed after an earlier test
        // in the same process had registered it.
        \Livewire\Livewire::componentHook(\App\Support\Flash\ToastBridge::class);

        // Company profile (docs/COMPANY_PROFILE.md). The logo wall is the library managed in HQ (PR 3,
        // section 9), in place of PR 1's DirectoryClientLogos, which read a folder; the renderer is PR 2's
        // designed profile (docs/company-profile/DESIGN.md), in place of the stub below.
        $this->app->bind(\App\Support\CompanyProfile\ClientLogos::class, \App\Support\CompanyProfile\LogoLibrary::class);
        $this->app->bind(\App\Support\CompanyProfile\CompanyProfileRenderer::class, \App\Support\CompanyProfile\PdfRenderer::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Re-run the HQ staff and active-client checks on Livewire update requests, not only on page loads.
        // (Livewire already re-runs 'auth' and 'can:' route middleware.)
        \Livewire\Livewire::addPersistentMiddleware([
            \App\Http\Middleware\HqStaff::class,
            \App\Http\Middleware\ClientActive::class,
        ]);


        // Permissions from config/access.php: $user->can('finance.view'), @can, can: middleware.
        // Anything that isn't a catalogue permission falls through to normal gates/policies.
        \Illuminate\Support\Facades\Gate::before(function ($user, string $ability) {
            return \App\Support\Access::isPermission($ability) ? \App\Support\Access::allows($user, $ability) : null;
        });

        // Settings and access › Key vault (docs/KEY_VAULT.md): the protected Owner role only. Deliberately not a
        // permission in config/access.php, so it is not on Roles and permissions and no role's "*" can reach it.
        \Illuminate\Support\Facades\Gate::define('key-vault', fn ($user) => \App\Support\KeyVault\KeyVault::allows($user));

        // The demo gate's API (docs/DEMO_LINKS.md): the gate is one server, so the first limit is the whole gate's;
        // the second keeps one token from being hammered through it
        \Illuminate\Support\Facades\RateLimiter::for('demo-gate', fn (\Illuminate\Http\Request $request) => [
            \Illuminate\Cache\RateLimiting\Limit::perMinute(300)->by('demo-gate:' . $request->ip()),
            \Illuminate\Cache\RateLimiting\Limit::perMinute(30)->by('demo-gate-token:' . sha1((string) $request->input('token'))),
        ]);

        // What an AI run is about (ai_runs.subject_type): short names, not class names (docs/OPPORTUNITIES.md 8.3)
        \Illuminate\Database\Eloquent\Relations\Relation::morphMap([
            'opportunity' => \App\Models\Opportunity::class,
            'meeting' => \App\Models\Meeting::class,
            'meeting_transcript' => \App\Models\MeetingTranscript::class,
            'questionnaire' => \App\Models\Questionnaire::class,
            'proposal' => \App\Models\Proposal::class,
            'statement_of_work' => \App\Models\StatementOfWork::class,
            'project_draft' => \App\Models\ProjectDraft::class,
            'milestone_plan' => \App\Models\MilestonePlan::class,
            'company_document_version' => \App\Models\CompanyDocumentVersion::class,
        ]);

        // Gzip for text answers (App\Http\Middleware\CompressResponses): registered once every provider has booted, so it
        // runs after Livewire's own RequestHandled listener, which writes @assets and its scripts into the page
        $this->app->booted(fn () => \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Foundation\Http\Events\RequestHandled::class,
            [\App\Http\Middleware\CompressResponses::class, 'handled'],
        ));

        // Uploads wait in Livewire's temporary folder before a screen keeps them: up to 20 MB (Company documents takes
        // scans that large; Livewire's own default is 12 MB). Each screen still checks its own limit and file types.
        config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:'.\App\Support\CompanyDocuments\Documents::MAX_KB]]);
    }
}
