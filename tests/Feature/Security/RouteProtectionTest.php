<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\AuthenticateGestionIaToken;
use App\Http\Middleware\AuthenticatePanelToken;
use App\Http\Middleware\EnsureIdentityIsValid;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/**
 * A route added later cannot silently skip the protections the others have: every state-changing route is rate limited
 * and every page is behind a valid sign-in. The few routes that are open on purpose are listed here, each with its reason.
 * The failure message names the route.
 */
class RouteProtectionTest extends TestCase
{
    /** State-changing routes that are not throttled, by route name. */
    private const UNTHROTTLED = [
        // Signing out must always work, also for a session that EnsureIdentityIsValid would refuse, and a limit could lock a user in.
        'logout',
    ];

    /** Pages that need no valid signed-in identity, by route name (null: unnamed, by URI). */
    private const OPEN_PAGES = [
        'login' => 'the sign-in page, guests only',
        'auth.microsoft.redirect' => 'starts the Microsoft sign-in, throttled',
        'auth.microsoft.callback' => 'finishes the Microsoft sign-in (state-protected), throttled',
        'up' => 'the framework health check (/up)',
        // Gestión IA G2: the panel decides who is looking itself (PanelViewer: a valid identity or a member-only session)
        // and shows only the sign-in screen to anyone else; its writes are throttled and checked by the same class.
        'gestion-ia.panel.show' => 'the verification panel, PanelViewer decides (sign-in screen, 403 or the checks)',
        'gestion-ia.panel.sign-in' => 'starts the Microsoft sign-in from the panel, fixed return targets, throttled',
        'gestion-ia.panel.done' => 'the end of the popup sign-in, shows only whether a session exists',
        'gestion-ia.panel.status' => 'whether a panel session exists and its pending count, throttled',
        'gestion-ia.panel.requests.index' => 'G3 «Mis solicitudes», PanelViewer decides; only the own requests of the person',
        'gestion-ia.panel.requests.create' => 'G3 request form, PanelViewer decides (sign-in screen, 403 or the form)',
        'gestion-ia.panel.requests.show' => 'G3 one own request by its ref, PanelViewer decides; a request of another person is a 404',
        'gestion-ia.panel.requests.image' => 'G3 screenshot of a request: requester, app approver or admin, else 403/404',
        'gestion-ia.panel.approvals.index' => 'G3 «Por aprobar», only the area approver of the app (PanelViewer), else 403',
        'gestion-ia.widget.script' => 'the public launcher script host apps include, no session',
        'gestion-ia.widget.style' => 'the public launcher stylesheet, no session',
    ];

    /**
     * @param  iterable<Route>  $routes
     * @return list<string> one line per problem, naming the route
     */
    private function violations(iterable $routes): array
    {
        $problems = [];

        foreach ($routes as $route) {
            $label = implode('|', $route->methods()).' /'.ltrim($route->uri(), '/').($route->getName() ? ' ['.$route->getName().']' : '');
            $middleware = array_values(array_filter($route->gatherMiddleware(), 'is_string'));
            $name = $route->getName() ?? '';
            $changesState = array_diff($route->methods(), ['GET', 'HEAD']) !== [];

            // The APIs have no sign-in: their own middleware checks HTTPS and the bearer token and rate limits every call
            // (also the failed ones). Every route under /api must carry one of them (the Panel's or Gestión IA's), and then
            // needs neither `auth` nor `throttle:`.
            if (str_starts_with(ltrim($route->uri(), '/'), 'api/')) {
                // A middleware with parameters (G3: AuthenticateGestionIaToken:bridge) counts by its class.
                $classes = array_map(fn ($name) => is_string($name) ? explode(':', $name, 2)[0] : $name, $middleware);
                if (array_intersect([AuthenticatePanelToken::class, AuthenticateGestionIaToken::class], $classes) === []) {
                    $problems[] = "{$label} is under /api without AuthenticatePanelToken or AuthenticateGestionIaToken.";
                }

                continue;
            }

            if ($changesState && ! $this->hasThrottle($middleware) && ! in_array($name, self::UNTHROTTLED, true)) {
                $problems[] = "{$label} changes state but has no throttle: middleware.";
            }

            // The health route has no name, so it is listed by its URI.
            if (! $changesState && ! array_key_exists($name !== '' ? $name : $route->uri(), self::OPEN_PAGES)) {
                if (! $this->hasAuth($middleware) || ! in_array(EnsureIdentityIsValid::class, $middleware, true)) {
                    $problems[] = "{$label} is a page that is not behind auth + EnsureIdentityIsValid.";
                }
            }

            if (str_starts_with(ltrim($route->uri(), '/'), 'admin') && ! in_array('can:administer', $middleware, true)) {
                $problems[] = "{$label} is under /admin without can:administer.";
            }
        }

        return $problems;
    }

    /** @param  list<string>  $middleware */
    private function hasThrottle(array $middleware): bool
    {
        foreach ($middleware as $item) {
            if (str_starts_with($item, 'throttle:') || str_starts_with($item, ThrottleRequests::class)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $middleware */
    private function hasAuth(array $middleware): bool
    {
        foreach ($middleware as $item) {
            if ($item === 'auth' || str_starts_with($item, 'auth:')) {
                return true;
            }
        }

        return false;
    }

    public function test_every_route_of_the_app_is_protected(): void
    {
        $routes = RouteFacade::getRoutes()->getRoutes();

        $this->assertGreaterThan(30, count($routes), 'The route table looks empty.');
        $this->assertSame([], $this->violations($routes), "Unprotected routes:\n".implode("\n", $this->violations($routes)));
    }

    public function test_the_open_lists_only_name_routes_that_exist(): void
    {
        // A stale entry would silently exempt a future route that reuses the name.
        foreach (array_merge(array_keys(self::OPEN_PAGES), self::UNTHROTTLED) as $name) {
            if ($name === 'up') {
                $this->assertSame('up', RouteFacade::getRoutes()->match(Request::create('/up'))->uri(), 'The health route is gone.');

                continue;
            }
            $this->assertTrue(RouteFacade::has($name), "The allow-list names the route [{$name}], which does not exist.");
        }
    }

    public function test_the_framework_storage_routes_are_not_registered(): void
    {
        // The local disk would serve (GET) and receive (PUT) files under /storage with no middleware. The app stores no
        // files, so the routes are switched off in AppServiceProvider.
        $this->assertFalse(RouteFacade::has('storage.local'));
        $this->assertFalse(RouteFacade::has('storage.local.upload'));
        $this->assertFalse(config('filesystems.disks.local.serve'));
    }

    public function test_the_check_catches_the_gaps_it_exists_for(): void
    {
        $post = new Route(['POST'], '/comentarios', fn () => 'x');
        $post->middleware(['web', 'auth', EnsureIdentityIsValid::class]);
        $put = new Route(['PUT'], '/items/{id}', fn () => 'x');
        $put->middleware(['web', 'auth', EnsureIdentityIsValid::class, 'throttle:comments']);
        $page = new Route(['GET', 'HEAD'], '/informe', fn () => 'x');
        $page->middleware(['web', 'auth']);
        $guestPage = new Route(['GET', 'HEAD'], '/publico', fn () => 'x');
        $guestPage->middleware(['web']);
        $admin = new Route(['GET', 'HEAD'], '/admin/nuevo', fn () => 'x');
        $admin->middleware(['web', 'auth', EnsureIdentityIsValid::class]);
        $good = new Route(['GET', 'HEAD'], '/bien', fn () => 'x');
        $good->middleware(['web', 'auth', EnsureIdentityIsValid::class]);

        $problems = $this->violations([$post, $put, $page, $guestPage, $admin, $good]);

        $this->assertCount(4, $problems, implode("\n", $problems));
        $this->assertStringContainsString('POST /comentarios', $problems[0]);
        $this->assertStringContainsString('no throttle', $problems[0]);
        $this->assertStringContainsString('GET|HEAD /informe', $problems[1]);
        $this->assertStringContainsString('GET|HEAD /publico', $problems[2]);
        $this->assertStringContainsString('GET|HEAD /admin/nuevo', $problems[3]);
        $this->assertStringContainsString('without can:administer', $problems[3]);
    }
}
