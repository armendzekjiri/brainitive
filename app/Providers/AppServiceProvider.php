<?php

namespace App\Providers;

use App\Contracts\Billing\BuildsReportData;
use App\Models\Board;
use App\Models\BoardView;
use App\Models\BookingPage;
use App\Models\Bookmark;
use App\Models\Capture;
use App\Models\ClientPortal;
use App\Models\Contract;
use App\Models\ContractCollection;
use App\Models\Document;
use App\Models\DocumentCollection;
use App\Models\InstanceSettings;
use App\Models\Item;
use App\Models\LeadForm;
use App\Models\Meeting;
use App\Models\Page;
use App\Models\PageReview;
use App\Models\Project;
use App\Models\ProjectHealthReport;
use App\Models\ProjectTemplate;
use App\Models\Release;
use App\Models\SavedFilter;
use App\Models\SnippetCollection;
use App\Models\ToolSecret;
use App\Models\User;
use App\Models\WorkloadAllocation;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Policies\BillingPolicy;
use App\Policies\BoardPolicy;
use App\Policies\BoardViewPolicy;
use App\Policies\BookingPagePolicy;
use App\Policies\BookmarkPolicy;
use App\Policies\CapturePolicy;
use App\Policies\ClientPortalPolicy;
use App\Policies\ContractCollectionPolicy;
use App\Policies\ContractPolicy;
use App\Policies\DocumentCollectionPolicy;
use App\Policies\DocumentPolicy;
use App\Policies\ItemPolicy;
use App\Policies\LeadFormPolicy;
use App\Policies\MeetingPolicy;
use App\Policies\PagePolicy;
use App\Policies\PageReviewPolicy;
use App\Policies\ProjectHealthReportPolicy;
use App\Policies\ProjectPolicy;
use App\Policies\ProjectTemplatePolicy;
use App\Policies\ReleasePolicy;
use App\Policies\SavedFilterPolicy;
use App\Policies\SnippetPolicy;
use App\Policies\ToolSecretPolicy;
use App\Policies\WorkloadPolicy;
use App\Policies\WorkspacePolicy;
use App\Support\Admin\InstanceMailConfig;
use App\Support\Admin\ProductionConfigWarnings;
use App\Support\Billing\ReportBuilder;
use App\Support\Boards\WorkflowGuard;
use App\Support\Helpdesks\Mail\FakeMailboxConnector;
use App\Support\Helpdesks\Mail\ImapMailboxConnector;
use App\Support\Helpdesks\Mail\MailboxConnector;
use App\Support\Helpdesks\Mail\MailHost;
use App\Support\Helpdesks\Mail\MailTransports;
use App\Support\Mail\BrandedMail;
use App\Support\Push\PushReportHandler;
use App\Support\Push\WebPushClient;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Minishlink\WebPush\WebPush;
use NotificationChannels\WebPush\ReportHandlerInterface;
use NotificationChannels\WebPush\WebPushChannel;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // SMTP saved in the admin console overrides .env mail config (see InstanceMailConfig).
        $this->app->afterResolving('mail.manager', fn () => InstanceMailConfig::apply());

        // billing report data, snapshot v1 (v1.38.0): documents render what the report builder computes
        $this->app->bind(BuildsReportData::class, ReportBuilder::class);

        // helpdesk mailboxes (v1.40.0, BRAI-79): the IMAP client, faked only in e2e (no network)
        $this->app->bind(MailboxConnector::class, fn () => MailHost::fake() ? new FakeMailboxConnector : new ImapMailboxConnector);
        $this->app->singleton(MailTransports::class);

        // board workflow rules (v1.52.0): rules + roles cached for one request / queue job
        $this->app->scoped(WorkflowGuard::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        InstanceSettings::flushCache();

        // Production with a development .env (APP_DEBUG=true, http APP_URL, mail to the log): a
        // warning in the log, at most hourly; mail is checked when it is sent (admin SMTP wins).
        ProductionConfigWarnings::reportAtBoot();
        Event::listen(MessageSending::class, [ProductionConfigWarnings::class, 'onMessageSending']);
        // a test or a long-lived process may handle several requests in one container: each starts with fresh rules
        Event::listen(RouteMatched::class, fn () => $this->app->forgetInstance(WorkflowGuard::class));

        // Reset links carry a secret token: build them from APP_URL, never from the request's
        // Host / X-Forwarded-Host (host-header poisoning would send the token elsewhere).
        ResetPassword::createUrlUsing(fn ($user, string $token) => rtrim((string) (config('app.url') ?: url('/')), '/')
            .route('password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()], false));

        // BRAI-155: branded mail layout — secured Markdown encoding + the password reset mail
        BrandedMail::register();

        Vite::prefetch(concurrency: 3);

        // e2e runs from the same checkout as `npm run dev`, whose public/hot would point every page at the
        // Vite dev server: no /build assets (offline shell), and loads from another host (legal.spec.ts).
        // e2e always serves the build.
        if ($this->app->environment('e2e')) {
            Vite::useHotFile(storage_path('e2e/vite.hot'));
        }

        // Web push (BRAI-154): one WebPush client for real notifications and the Profile test push
        // (faked in e2e), and a report handler that records each push service answer on the
        // subscription and flags expired ones instead of deleting them. Overrides the package's
        // bindings (app providers boot after package providers).
        $this->app->when(WebPushChannel::class)->needs(WebPush::class)->give(fn (): WebPush => WebPushClient::make());
        $this->app->when(WebPushChannel::class)->needs(ReportHandlerInterface::class)->give(PushReportHandler::class);

        // OAuth 2.1 (Passport) — powers the remote MCP server connect flow for
        // ChatGPT / Claude. The consent screen shown during "Add connector" is
        // our branded view; tokens are long-lived so connectors stay linked.
        Passport::authorizationView(fn ($parameters) => view('mcp.authorize', $parameters));
        Passport::tokensExpireIn(now()->addDays(30));
        Passport::refreshTokensExpireIn(now()->addDays(60));
        Passport::personalAccessTokensExpireIn(now()->addYear());
        // `capture` is the browser extension's scope: it only reaches /api/ext/v1, never
        // /mcp or the CLI API (RejectCaptureTokens).
        Passport::tokensCan([
            'mcp:use' => 'Use MCP server',
            'cli' => 'Use the Brainitive CLI (task lists)',
            'capture' => 'Save pages, links, notes and screenshots to your workspaces and search them',
        ]);
        // an OAuth client that asks for no scope (an MCP connector) gets `mcp:use`: MCP refuses scope-less tokens
        Passport::defaultScopes(['mcp:use']);

        // Queue workers are long-lived: re-read instance settings (mail, verification) per job.
        Queue::before(function () {
            InstanceSettings::flushCache();

            if ($this->app->resolved('mail.manager')) {
                InstanceMailConfig::apply();
            }
        });

        // Joining invited workspaces needs a proven address (the link in the verification mail)
        Event::listen(Verified::class, function (Verified $event) {
            if ($event->user instanceof User) {
                WorkspaceInvitation::acceptPendingForUser($event->user);
            }
        });

        Event::listen(Login::class, function (Login $event) {
            if ($event->user instanceof User) {
                User::whereKey($event->user->getAuthIdentifier())->toBase()->update(['last_login_at' => now()]);
            }
        });

        // Register policies
        Gate::policy(Workspace::class, WorkspacePolicy::class);
        Gate::policy(Project::class, ProjectPolicy::class);
        Gate::policy(Board::class, BoardPolicy::class);
        Gate::policy(BoardView::class, BoardViewPolicy::class);
        Gate::policy(Release::class, ReleasePolicy::class);
        Gate::policy(Page::class, PagePolicy::class);
        Gate::policy(PageReview::class, PageReviewPolicy::class); // BRAI-80
        Gate::policy(Bookmark::class, BookmarkPolicy::class);
        Gate::policy(Item::class, ItemPolicy::class);
        Gate::policy(SnippetCollection::class, SnippetPolicy::class);
        Gate::policy(ProjectTemplate::class, ProjectTemplatePolicy::class);
        Gate::policy(LeadForm::class, LeadFormPolicy::class);
        Gate::policy(Capture::class, CapturePolicy::class);
        Gate::policy(ProjectHealthReport::class, ProjectHealthReportPolicy::class);
        Gate::policy(WorkloadAllocation::class, WorkloadPolicy::class);
        Gate::policy(ClientPortal::class, ClientPortalPolicy::class); // client portal, team side (v1.42.0, BRAI-73)
        Gate::policy(Meeting::class, MeetingPolicy::class); // online meetings (v1.42.0, BRAI-147)
        Gate::policy(BookingPage::class, BookingPagePolicy::class); // booking pages (v1.45.0, BRAI-158)
        Gate::policy(DocumentCollection::class, DocumentCollectionPolicy::class); // documents (v1.56.0)
        Gate::policy(Document::class, DocumentPolicy::class);
        Gate::policy(SavedFilter::class, SavedFilterPolicy::class); // filters (v1.56.0)
        Gate::policy(ContractCollection::class, ContractCollectionPolicy::class); // contracts (v1.56.0)
        Gate::policy(Contract::class, ContractPolicy::class);
        Gate::policy(ToolSecret::class, ToolSecretPolicy::class); // Tools → one-time secret (v1.56.0)
        // client billing (v1.38.0): workspace admins only
        Gate::define('manageBilling', [BillingPolicy::class, 'manageBilling']);

        // Resolve page from project's allPages() so child pages (e.g. documents inside folders) are found
        // Explicit binders run BEFORE implicit binding, so {workspace} / {project} are still raw
        // slugs here: resolve them ourselves. A page only binds inside the URL's own project —
        // otherwise policies would check the page's project while the controller trusts the URL's.
        Route::bind('page', function (string $value, $route) {
            $project = self::routeProject($route);
            if ($project === false) {
                abort(404);
            }
            // anything that is not a UUID (an old /pages/80 link) is "not found", not a database error:
            // PostgreSQL refuses to compare its uuid column with other text
            if (! Str::isUuid($value)) {
                abort(404);
            }

            return $project
                ? $project->allPages()->where('uuid', $value)->firstOrFail()
                : Page::where('uuid', $value)->firstOrFail();
        });

        // Resolve bookmark from workspace (slug) when in workspace context
        Route::bind('bookmark', function (string $value, $route) {
            $workspace = self::routeWorkspace($route);
            if ($workspace === false) {
                abort(404);
            }

            return $workspace
                ? $workspace->bookmarks()->where('slug', $value)->firstOrFail()
                : Bookmark::where('slug', $value)->firstOrFail();
        });
    }

    /**
     * The {workspace} of a route (model or raw slug): null when the route has none, false when
     * the slug matches no workspace.
     */
    private static function routeWorkspace($route): Workspace|false|null
    {
        $workspace = $route->parameter('workspace');
        if ($workspace === null || $workspace instanceof Workspace) {
            return $workspace;
        }

        return Workspace::where('slug', (string) $workspace)->first() ?? false;
    }

    /**
     * The {project} of a route, scoped to its {workspace}: null when the route has none, false
     * when it doesn't resolve.
     */
    private static function routeProject($route): Project|false|null
    {
        $project = $route->parameter('project');
        if ($project === null || $project instanceof Project) {
            return $project;
        }
        $workspace = self::routeWorkspace($route);
        if ($workspace === false) {
            return false;
        }

        return Project::query()
            ->when($workspace, fn ($q) => $q->where('workspace_id', $workspace->id))
            ->where('slug', (string) $project)
            ->first() ?? false;
    }
}
