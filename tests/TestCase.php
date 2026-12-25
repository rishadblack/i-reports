<?php

namespace Rishadblack\IReports\Tests;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Livewire\LivewireServiceProvider;
use Maatwebsite\Excel\ExcelServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Rishadblack\IReports\IReportsServiceProvider;

abstract class TestCase extends Orchestra
{
    /**
     * @return array<int, class-string<ServiceProvider>>
     */
    protected function getPackageProviders($app): array
    {
        return [
            LivewireServiceProvider::class,
            ExcelServiceProvider::class,
            IReportsServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('database.default', 'testing');

        if ($this->serverConnection() !== null) {
            $app['config']->set('database.connections.testing', $this->serverConnection());
        }

        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('filesystems.disks.exports', ['driver' => 'local', 'root' => storage_path('app/exports-test')]);
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('livewire.class_namespace', 'App\Livewire');
        $app['config']->set('i-reports.report_namespace', 'Reports');
        $app['config']->set('i-reports.report_suffix', 'Report');
        $app['config']->set('i-reports.presets.enabled', true);
        $app['config']->set('i-reports.queue.enabled', true);
        $app['config']->set('i-reports.queue.disk', 'exports');
        $app['config']->set('i-reports.route_throttle', '60,1');
        $app['config']->set('view.paths', [__DIR__.'/Fixtures/resources/views']);
    }

    /**
     * Runs on in-memory SQLite, or on the server named by I_REPORTS_TEST_DB_* (used in CI). That
     * database is emptied before every test.
     *
     * @return array<string, mixed>|null
     */
    protected function serverConnection(): ?array
    {
        $driver = getenv('I_REPORTS_TEST_DB_DRIVER');

        if (! in_array($driver, ['mysql', 'pgsql'], true)) {
            return null;
        }

        return [
            'driver' => $driver,
            'host' => getenv('I_REPORTS_TEST_DB_HOST') ?: '127.0.0.1',
            'port' => getenv('I_REPORTS_TEST_DB_PORT'),
            // Every worker of a parallel run needs a database of its own: i_reports_test_1, _2, ...
            'database' => rtrim('i_reports_test_'.getenv('TEST_TOKEN'), '_'),
            'username' => getenv('I_REPORTS_TEST_DB_USERNAME'),
            'password' => getenv('I_REPORTS_TEST_DB_PASSWORD') ?: '',
            'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8',
            'prefix' => '',
            'strict' => true,
        ];
    }

    protected function defineDatabaseMigrations(): void
    {
        if ($this->serverConnection() !== null) {
            Schema::dropAllTables();
        }

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('countries', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('city');
            $table->foreignId('country_id')->nullable();
            $table->decimal('amount', 10, 2)->default(0);
            $table->boolean('active')->default(true);
            $table->date('joined_at')->nullable();
            $table->string('secret')->nullable();
            $table->foreignId('profile_id')->nullable();
            $table->foreignId('referrer_id')->nullable();
        });

        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable();
            $table->string('phone');
            $table->string('kind')->default('active');
            $table->softDeletes();
        });

        Schema::create('notes', function (Blueprint $table) {
            $table->id();
            $table->string('notable_type');
            $table->unsignedBigInteger('notable_id');
            $table->string('body');
        });

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
