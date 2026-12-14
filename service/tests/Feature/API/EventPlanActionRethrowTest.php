<?php

namespace Tests\Feature\API;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Controllers\EventPlanningController;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every action's rethrow list (`catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|
 * AuthorizationException ...) { throw $e; }`): an HttpResponseException, an AuthenticationException or an
 * AuthorizationException raised inside an action's try block leaves the action as it is (Laravel answers it:
 * the exception's own response, 401, 403), not logged and answered 500 by the action's catch (\Exception).
 * Nothing the actions call throws these three today, so the failure is staged (MUT-8 "Who can reach a method",
 * 2026-12-12: "it would need a staged failure" is never equivalence): the first query the action runs throws
 * it (Connection::beforeExecuting), with the action called directly, as the router would, with the request.
 */
class EventPlanActionRethrowTest extends TestCase
{
    use RefreshDatabase;

    /** the exception the next query throws, while an action runs */
    private ?\Throwable $staged = null;

    /** @return array<string, array{0: \Closure(): \Throwable}> */
    public static function exceptions(): array
    {
        return [
            'HttpResponseException' => [static fn (): \Throwable => new HttpResponseException(new JsonResponse(['staged' => true], 418))],
            'AuthenticationException' => [static fn (): \Throwable => new AuthenticationException('staged')],
            'AuthorizationException' => [static fn (): \Throwable => new AuthorizationException('staged')],
        ];
    }

    #[Test]
    #[DataProvider('exceptions')]
    public function test_every_action_lets_the_exception_through(\Closure $make): void
    {
        $partition = IdentityPartition::create(['record_id' => 'partition-ep-rethrow', 'name' => 'Rethrow', 'is_active' => true]);
        $root = IdentityUser::create([
            'record_id' => 'user-ep-rethrow-root', 'partition_id' => $partition->record_id, 'username' => 'eprethrowroot',
            'email' => 'eprethrowroot@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $root->partitions()->attach($partition->record_id);
        $root->setSystemUser(true);
        Auth::setUser($root);
        DB::connection()->beforeExecuting(function (): void {
            if ($this->staged !== null) {
                throw $this->staged;
            }
        });

        $controller = app(EventPlanningController::class);
        $source = file((string) (new \ReflectionClass($controller))->getFileName());
        $actions = array_values(array_filter(
            (new \ReflectionClass($controller))->getMethods(\ReflectionMethod::IS_PUBLIC),
            static fn (\ReflectionMethod $m): bool => $m->getFileName() === (new \ReflectionClass(EventPlanningController::class))->getFileName()
                && str_contains(implode('', array_slice($source, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1)),
                    'catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException'),
        ));
        $this->assertCount(52, $actions, 'the actions with a rethrow list (52 on 2026-12-12)');

        $missed = [];
        foreach ($actions as $action) {
            $args = [];
            foreach ($action->getParameters() as $parameter) {
                $type = $parameter->getType();
                $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : 'string';
                if (is_a($typeName, Request::class, true)) {
                    // search needs its term; store reads the validated title before its first query
                    $request = $typeName::create('/api/event-plans/staged', 'POST', $action->getName() === 'search' ? ['q' => 'staged'] : []);
                    if ($request instanceof FormRequest) {
                        $request->setContainer($this->app);
                        $request->setValidator(Validator::make(['title' => 'Staged'], ['title' => 'string']));
                    }
                    $request->attributes->set('authenticated_user', $root);
                    $request->attributes->set('partition_id', $partition->record_id);
                    $request->setUserResolver(static fn () => $root);
                    $this->app->instance('request', $request);
                    $args[] = $request;
                } elseif ($typeName === 'int') {
                    $args[] = $parameter->getName() === 'year' ? 2026 : 3;
                } elseif ($parameter->getName() === 'date') {
                    $args[] = '2026-03-14';
                } else {
                    $args[] = (string) Str::uuid();
                }
            }
            $exception = $make();
            $this->staged = $exception;
            try {
                $answer = $action->invokeArgs($controller, $args);
                $missed[] = $action->getName().': answered '.($answer instanceof JsonResponse ? $answer->getStatusCode().' '.substr((string) $answer->getContent(), 0, 160) : get_debug_type($answer));
            } catch (\Throwable $thrown) {
                if ($thrown !== $exception) {
                    $missed[] = $action->getName().': threw '.get_class($thrown).': '.$thrown->getMessage();
                }
            } finally {
                $this->staged = null;
            }
        }
        $this->assertSame([], $missed);
    }
}
