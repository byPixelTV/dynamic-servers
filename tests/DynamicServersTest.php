<?php

use App\Enums\ServerState;
use App\Models\ApiKey;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Services\Acl\Api\AdminAcl;
use App\Services\Servers\ServerCreationService;
use ByPixelTV\Dynamicservers\Http\Controllers\DynamicServerController;
use ByPixelTV\Dynamicservers\Http\Requests\DynamicServerApiRequest;
use ByPixelTV\Dynamicservers\Jobs\AutoScaleDynamicTemplate;
use ByPixelTV\Dynamicservers\Jobs\RebuildDynamicTemplate;
use ByPixelTV\Dynamicservers\Jobs\StopAndDeleteDynamicServer;
use ByPixelTV\Dynamicservers\Models\DynamicTemplate;
use ByPixelTV\Dynamicservers\Models\DynamicTemplateServer;
use ByPixelTV\Dynamicservers\Repositories\DynamicServerRepository;
use ByPixelTV\Dynamicservers\Services\DynamicServerCreationService;
use ByPixelTV\Dynamicservers\Services\DynamicServerLifecycleService;
use ByPixelTV\Dynamicservers\Services\DynamicServerStatusService;
use Illuminate\Bus\Dispatcher;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Bus\Dispatcher as DispatcherContract;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher as Events;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Testing\Fakes\BusFake;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class DynamicServersTest extends TestCase
{
    private Application $app;

    private Manager $db;

    protected function setUp(): void
    {
        parent::setUp();
        Facade::clearResolvedInstances();
        $this->app = new Application(dirname(__DIR__));
        $this->app->instance('config', new Config);
        $events = new Events($this->app);
        $this->app->instance('events', $events);
        Facade::setFacadeApplication($this->app);
        $this->app->instance('cache', new Repository(new ArrayStore));
        $bus = new BusFake(new Dispatcher($this->app));
        $this->app->instance(DispatcherContract::class, $bus);
        $this->app->instance('bus', $bus);
        $this->app->instance('log', new NullLogger);
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->zeroOrMoreTimes();
        $this->app->instance(ExceptionHandler::class, $handler);
        $this->db = new Manager($this->app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setEventDispatcher($events);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        $this->app->instance('db', $this->db->getDatabaseManager());
        $this->app->instance('db.schema', $this->db->schema());
        DynamicTemplate::clearBootedModels();
        $this->db->schema()->create('dynamic_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name')->default('Lobby');
            $table->boolean('auto_creation')->default(false);
            $table->integer('min_servers')->default(2);
            $table->timestamps();
        });
        $migration = require dirname(__DIR__).'/database/migrations/2026_11_10_000000_add_rebuild_state_to_dynamic_templates.php';
        $migration->up();
        $this->db->schema()->create('dynamic_template_servers', function (Blueprint $table) {
            $table->id();
            $table->integer('dynamic_template_id');
            $table->integer('server_id');
            $table->timestamps();
        });
        $this->db->schema()->create('servers', function (Blueprint $table) {
            $table->id();
            $table->string('uuid');
            $table->string('name');
            $table->string('status')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->db->getConnection()->disconnect();
        Facade::clearResolvedInstances();
        parent::tearDown();
    }

    private function template(): DynamicTemplate
    {
        return DynamicTemplate::query()->create(['name' => 'Lobby']);
    }

    private function link(DynamicTemplate $template, ?string $status = null): int
    {
        $id = $this->db->table('servers')->insertGetId(['uuid' => 'uuid-'.random_int(1, 999999), 'name' => 'Lobby', 'status' => $status]);
        DynamicTemplateServer::query()->create(['dynamic_template_id' => $template->id, 'server_id' => $id]);

        return $id;
    }

    public function test_stop_disables_healing_cancels_rebuild_and_queues_only_template_servers(): void
    {
        $template = $this->template();
        $other = $this->template();
        $id = $this->link($template);
        $this->link($other);
        $template->forceFill(['auto_creation' => true, 'rebuild_token' => 'old'])->saveQuietly();
        self::assertSame(1, (new DynamicServerLifecycleService)->stop($template));
        self::assertFalse($template->fresh()->auto_creation);
        self::assertNull($template->fresh()->rebuild_token);
        Bus::assertDispatched(StopAndDeleteDynamicServer::class, fn ($job) => $job->serverId === $id);
        Bus::assertDispatchedTimes(StopAndDeleteDynamicServer::class, 1);
    }

    public function test_rebuild_enables_healing_and_blocks_manual_creation(): void
    {
        $template = $this->template();
        $token = (new DynamicServerLifecycleService)->rebuild($template);
        self::assertTrue($template->fresh()->auto_creation);
        self::assertSame($token, $template->fresh()->rebuild_token);
        Bus::assertDispatched(RebuildDynamicTemplate::class, fn ($job) => $job->token === $token);
        $creation = new DynamicServerCreationService(Mockery::mock(ServerCreationService::class));
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Server creation is paused');
        $creation->create($template);
    }

    public function test_auto_creation_checks_disabled_state_inside_creation_lock(): void
    {
        $template = $this->template();
        $creation = new DynamicServerCreationService(Mockery::mock(ServerCreationService::class));
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Auto creation is disabled');
        $creation->create($template, true);
    }

    public function test_rebuild_does_not_scale_until_all_links_are_deleted(): void
    {
        $template = $this->template();
        $id = $this->link($template);
        $token = (new DynamicServerLifecycleService)->rebuild($template);
        // Stub the daemon and remove the corresponding link on server deletion,
        // just as the plugin provider's Server::deleting observer does.
        Server::deleting(fn ($server) => DynamicTemplateServer::query()->where('server_id', $server->id)->delete());
        $repository = Mockery::mock(DynamicServerRepository::class);
        $repository->shouldReceive('setServer')->with(Mockery::type(Server::class))->andReturnSelf();
        $repository->shouldReceive('getDetails')->once()->andReturn(['state' => 'offline']);
        $repository->shouldReceive('delete')->once();
        $job = (new RebuildDynamicTemplate($template->id, $token))->withFakeQueueInteractions();
        $job->handle($repository);
        $job->assertReleased(1);
        self::assertFalse(Server::query()->whereKey($id)->exists());
        self::assertSame($token, $template->fresh()->rebuild_token);
        Bus::assertNotDispatched(AutoScaleDynamicTemplate::class);
        (new RebuildDynamicTemplate($template->id, $token))->handle($repository);
        self::assertNull($template->fresh()->rebuild_token);
        self::assertTrue($template->fresh()->auto_creation);
        Bus::assertDispatched(AutoScaleDynamicTemplate::class);
    }

    public function test_daemon_deletion_failure_keeps_server_and_pauses_rebuild(): void
    {
        $template = $this->template();
        $id = $this->link($template);
        $token = (new DynamicServerLifecycleService)->rebuild($template);
        $repository = Mockery::mock(DynamicServerRepository::class);
        $repository->shouldReceive('setServer')->andReturnSelf();
        $repository->shouldReceive('getDetails')->andReturn(['state' => 'offline']);
        $repository->shouldReceive('delete')->once()->andThrow(new RuntimeException('Wings unavailable'));
        try {
            (new RebuildDynamicTemplate($template->id, $token))->handle($repository);
            self::fail('Deletion failure must trigger a queue retry.');
        } catch (RuntimeException $exception) {
            self::assertSame('Wings unavailable', $exception->getMessage());
        }
        self::assertTrue(Server::query()->whereKey($id)->exists());
        self::assertSame($token, $template->fresh()->rebuild_token);
        Bus::assertNotDispatched(AutoScaleDynamicTemplate::class);
        self::assertFalse(Cache::has("dynamicservers:deleting:{$id}"));
    }

    public function test_busy_lifecycle_lock_rejects_controls_without_mutating_template(): void
    {
        $template = $this->template();
        $lock = Cache::lock("dynamicservers:lifecycle:{$template->id}", 180);
        $lock->get();
        try {
            (new DynamicServerLifecycleService)->rebuild($template);
            self::fail('Concurrent controls must be rejected.');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->getStatusCode());
        } finally {
            $lock->release();
        }
        self::assertFalse($template->fresh()->auto_creation);
        self::assertNull($template->fresh()->rebuild_token);
    }

    public function test_stale_rebuild_cannot_finish_newer_rebuild(): void
    {
        $template = $this->template();
        $template->forceFill(['rebuild_token' => 'new'])->saveQuietly();
        (new RebuildDynamicTemplate($template->id, 'old'))->handle(Mockery::mock(DynamicServerRepository::class));
        self::assertSame('new', $template->fresh()->rebuild_token);
        Bus::assertNotDispatched(AutoScaleDynamicTemplate::class);
    }

    public function test_failed_rebuild_can_be_retried_without_resuming_scaling(): void
    {
        $template = $this->template();
        $lifecycle = new DynamicServerLifecycleService;
        $token = $lifecycle->rebuild($template);
        (new RebuildDynamicTemplate($template->id, $token))->failed(new RuntimeException('daemon unavailable'));
        self::assertNotNull($template->fresh()->rebuild_error);
        self::assertSame($token, $template->fresh()->rebuild_token);
        $newToken = $lifecycle->rebuild($template);
        self::assertNotSame($token, $newToken);
        self::assertNull($template->fresh()->rebuild_error);
    }

    public function test_live_count_distinguishes_installing_unreachable_and_running_and_filters_template(): void
    {
        $template = $this->template();
        $this->link($template);
        $this->link($template, ServerState::Installing->value);
        $this->link($template);
        $this->link($this->template());
        $repository = Mockery::mock(DynamicServerRepository::class);
        $repository->shouldReceive('setServer')->andReturnSelf();
        $repository->shouldReceive('getDetails')->once()->andReturn(['state' => 'running'])->ordered();
        $repository->shouldReceive('getDetails')->once()->andThrow(new RuntimeException('Unreachable'))->ordered();
        $this->app->instance(DynamicServerRepository::class, $repository);
        $data = (new DynamicServerStatusService)->status($template->id);
        self::assertSame(3, $data['counts']['total']);
        self::assertSame(1, $data['counts']['running']);
        self::assertSame(1, $data['counts']['installing']);
        self::assertSame(1, $data['counts']['unknown']);
        self::assertCount(3, $data['servers']);
    }

    public function test_api_authorization_requires_key_acl_and_user_permission(): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $key = new ApiKey;
        $key->forceFill(['key_type' => ApiKey::TYPE_APPLICATION, 'permissions' => ['dynamicTemplate' => AdminAcl::READ]]);
        $user->shouldReceive('currentAccessToken')->andReturn($key);
        $user->shouldReceive('isRootAdmin')->andReturn(false);
        $gate = Mockery::mock(Gate::class);
        $gate->shouldReceive('forUser')->andReturnSelf();
        $gate->shouldReceive('check')->with('view dynamicTemplate', [])->andReturn(true);
        $gate->shouldReceive('check')->with('createServer dynamicTemplate', [])->andReturn(true);
        $gate->shouldReceive('check')->with('update dynamicTemplate', [])->andReturn(false);
        $this->app->instance(Gate::class, $gate);
        $request = DynamicServerApiRequest::create('/templates', 'GET');
        $request->setUserResolver(fn () => $user);
        $request->setRouteResolver(fn () => new Route('GET', '/templates', [DynamicServerController::class, 'index']));
        self::assertTrue($request->authorize());
        $request->setMethod('POST');
        $request->setRouteResolver(fn () => new Route('POST', '/servers', [DynamicServerController::class, 'create']));
        self::assertFalse($request->authorize());
        $key->permissions = ['dynamicTemplate' => AdminAcl::READ | AdminAcl::WRITE];
        self::assertTrue($request->authorize());
        $request->setRouteResolver(fn () => new Route('POST', '/stop', [DynamicServerController::class, 'stop']));
        self::assertFalse($request->authorize());
    }

    public function test_strict_daemon_client_distinguishes_404_from_server_errors(): void
    {
        $this->app->instance(Factory::class, new Factory);
        Http::fake([
            'wings.example/api/servers/missing?keep_backups=1' => Http::response([], 404),
            'wings.example/api/servers/missing' => Http::response([], 404),
            'wings.example/api/servers/broken' => Http::response([], 503),
        ]);
        $repository = Mockery::mock(DynamicServerRepository::class)->makePartial();
        $repository->shouldReceive('getHttpClient')->andReturnUsing(fn () => Http::baseUrl('http://wings.example'));
        $server = (new Server)->forceFill(['uuid' => 'missing']);
        $server->setRelation('node', new Node);
        $repository->setServer($server);
        self::assertSame(['state' => 'missing'], $repository->getDetails());
        $repository->delete(); // A repeated deletion is successful after a confirmed 404.
        $repository->delete(keepBackups: true);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && $request->url() === 'http://wings.example/api/servers/missing');
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && $request->url() === 'http://wings.example/api/servers/missing?keep_backups=1');
        $server->uuid = 'broken';
        try {
            $repository->getDetails();
            self::fail('503 must not be reported as missing.');
        } catch (RequestException $exception) {
            self::assertSame(503, $exception->response->status());
        }
        $this->expectException(RequestException::class);
        $repository->delete();
    }

    public function test_api_reports_ids_when_a_batch_is_partially_created(): void
    {
        $this->app->instance(Illuminate\Contracts\Routing\ResponseFactory::class, new ResponseFactory(
            Mockery::mock(Illuminate\Contracts\View\Factory::class),
            Mockery::mock(Redirector::class),
        ));
        $request = Mockery::mock(DynamicServerApiRequest::class)->makePartial();
        $request->shouldReceive('validate')->once()->andReturn(['amount' => 2]);
        $template = $this->template();
        $server = (new Server)->forceFill(['id' => 12, 'uuid' => 'new-server', 'name' => 'Lobby']);
        $creation = Mockery::mock(DynamicServerCreationService::class);
        $creation->shouldReceive('create')->with($template)->once()->andReturn($server)->ordered();
        $creation->shouldReceive('create')->with($template)->once()->andThrow(new RuntimeException('No free allocations'))->ordered();
        $response = (new DynamicServerController)->create($request, $template, $creation);
        self::assertSame(207, $response->getStatusCode());
        $data = $response->getData(true);
        self::assertSame(['created' => 1, 'requested' => 2], $data['meta']);
        self::assertSame(12, $data['data'][0]['id']);
    }

    public function test_routes_are_unique_cacheable_and_use_numeric_template_ids(): void
    {
        $router = new Router($this->app['events'], $this->app);
        $this->app->instance('router', $router);
        $router->middleware(['api', 'application-api', 'throttle:api.application'])
            ->prefix('api/application/dynamicservers')->name('api.application.dynamicservers.')
            ->group(dirname(__DIR__).'/routes/api.php');
        $routes = $router->getRoutes();
        self::assertCount(8, $routes);
        $names = [];
        foreach ($routes as $route) {
            $names[] = $route->getName();
            self::assertContains('api', $route->middleware());
            self::assertContains('application-api', $route->middleware());
        }
        self::assertCount(count($names), array_unique($names));
        self::assertNotEmpty($routes->compile());
    }
}
