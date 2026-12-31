<?php

namespace Tests\Feature;

use App\Support\HorizonInstanceLock;
use Illuminate\Support\Facades\DB;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\Events\SupervisorLooped;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\Supervisor;
use Mockery;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HorizonResourceGuardTest extends TestCase
{
    private string $lockPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lockPath = tempnam(sys_get_temp_dir(), 'horizon');
        $this->app->bind(HorizonInstanceLock::class, fn (): HorizonInstanceLock => new HorizonInstanceLock($this->lockPath));
    }

    protected function tearDown(): void
    {
        unlink($this->lockPath);

        parent::tearDown();
    }

    public function test_second_local_horizon_is_refused(): void
    {
        $this->app['env'] = 'local';
        $this->mock(MasterSupervisorRepository::class)->shouldNotReceive('find');
        $running = new HorizonInstanceLock($this->lockPath);
        $running->acquire();

        $this->artisan('horizon')
            ->expectsOutputToContain('Horizon is already running on this machine.')
            ->assertFailed();

        $running->release();
    }

    public function test_local_horizon_releases_its_lock_when_it_stops(): void
    {
        $this->app['env'] = 'local';
        $this->stopHorizonEarly();

        $this->artisan('horizon')->expectsOutputToContain('A master supervisor is already running on this machine.');

        $next = new HorizonInstanceLock($this->lockPath);
        $this->assertTrue($next->acquire());
        $next->release();
    }

    public function test_production_horizon_ignores_the_lock(): void
    {
        $this->app['env'] = 'production';
        $this->stopHorizonEarly();
        $running = new HorizonInstanceLock($this->lockPath);
        $running->acquire();

        $this->artisan('horizon')->expectsOutputToContain('A master supervisor is already running on this machine.');

        $running->release();
    }

    /**
     * @return array<string, array{0: class-string, 1: class-string}>
     */
    public static function loopEvents(): array
    {
        return [
            'master' => [MasterSupervisorLooped::class, MasterSupervisor::class],
            'supervisor' => [SupervisorLooped::class, Supervisor::class],
        ];
    }

    #[DataProvider('loopEvents')]
    public function test_supervisors_release_idle_database_connections(string $event, string $supervisor): void
    {
        $connection = DB::connection();
        $connection->select('select 1');
        $this->assertInstanceOf(PDO::class, $connection->getRawPdo());

        $process = Mockery::spy($supervisor);
        $process->options = (object) ['memory' => 128];

        event(new $event($process));

        $this->assertNull($connection->getRawPdo());
        $this->assertCount(1, $connection->select('select 1'));
    }

    /**
     * Make Horizon's own command return before it starts any workers.
     */
    private function stopHorizonEarly(): void
    {
        config(['database.redis.client' => 'none']);
        $this->mock(MasterSupervisorRepository::class)->shouldReceive('find')->once()->andReturn((object) []);
    }
}
