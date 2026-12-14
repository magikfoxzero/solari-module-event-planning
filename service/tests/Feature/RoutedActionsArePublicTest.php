<?php

namespace Tests\Feature;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Contracts\ControllerDispatcher as ControllerDispatcherContract;
use NewSolari\Core\Testing\RoutedActionsArePublic;
use NewSolari\Core\Testing\WebosControllerDispatcher;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Routed actions as webos calls them. webos serves this service's routes without callAction(), so a
 * non-public action answers 500 there although a plain service would still call it (core's
 * NewSolari\Core\Testing\RoutedActionsArePublic and WebosControllerDispatcher say why). Two checks:
 * - every action this service routes exists and is public (reflection, names the route);
 * - this service's TestCase dispatches like webos (DispatchesActionsLikeWebos), so the HTTP tests that reach an
 *   action fail when it is not public; that is what lets a mutation run kill a routed action's visibility mutant.
 */
class RoutedActionsArePublicTest extends TestCase
{
    #[Test]
    public function testEveryRoutedActionIsPublic(): void
    {
        RoutedActionsArePublic::assert($this->app['router'], ['NewSolari\\EventPlanning\\']);
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function testRoutedActionsAreDispatchedLikeWebos(): void
    {
        $this->assertInstanceOf(WebosControllerDispatcher::class, $this->app->make(ControllerDispatcherContract::class));
        // true where this service's App\Http\Controllers\Controller inherits Illuminate's callAction()
        $this->assertSame(method_exists(\App\Http\Controllers\Controller::class, 'callAction'),
            WebosControllerDispatcher::callsActionLikeWebos(new RoutedActionsProbeController));
        $this->app['router']->get('/mut8-routes-probe/shown', [RoutedActionsProbeController::class, 'shown']);
        $this->app['router']->get('/mut8-routes-probe/hidden', [RoutedActionsProbeController::class, 'hidden']);

        $this->getJson('/mut8-routes-probe/shown')->assertOk()->assertExactJson(['ok' => 'shown']);
        $this->withoutExceptionHandling();
        try {
            $this->getJson('/mut8-routes-probe/hidden');
            $this->fail('a protected routed action was reached');
        } catch (\Error|\BadMethodCallException $e) {
            // webos (no __call()): Error "Call to protected method ...::hidden() from scope ..."; a controller that
            // inherits Illuminate's __call() gets "Method ...::hidden does not exist." instead. Both answer 500.
            $probe = preg_quote(RoutedActionsProbeController::class.'::hidden', '/');
            $this->assertMatchesRegularExpression('/^(Call to protected method '.$probe.'\(\) from scope |Method '.$probe.' does not exist\.$)/',
                $e->getMessage());
        }
    }
}

class RoutedActionsProbeController extends \App\Http\Controllers\Controller
{
    public function shown(): JsonResponse
    {
        return new JsonResponse(['ok' => 'shown']);
    }

    protected function hidden(): JsonResponse
    {
        return new JsonResponse(['ok' => 'hidden']);
    }
}
