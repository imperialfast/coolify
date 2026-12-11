<?php

use App\Events\BackupCreated;
use App\Jobs\DatabaseBackupJob;
use App\Models\Application;
use App\Models\ApplicationDeploymentQueue;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\ScheduledDatabaseBackup;
use App\Models\Server;
use App\Models\ServiceDatabase;
use App\Models\StandaloneDocker;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Server::flushIdentityMap();
    Storage::fake('ssh-keys');
    Storage::fake('ssh-mux');
    Event::fake([BackupCreated::class]);
    Notification::fake();
    config(['constants.ssh.mux_enabled' => false]);
    InstanceSettings::forceCreate(['id' => 0]);

    $this->team = Team::factory()->create();
    $this->server = Server::factory()->create([
        'team_id' => $this->team->id,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => $this->team->id])->id,
    ]);
    $this->server->settings()->update(['is_reachable' => true, 'is_usable' => true]);
    $destination = StandaloneDocker::where('server_id', $this->server->id)->firstOrFail();
    $project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->application = Application::factory()->create([
        'name' => 'compose-app',
        'build_pack' => 'dockercompose',
        'team_id' => $this->team->id,
        'environment_id' => Environment::factory()->create(['project_id' => $project->id])->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'docker_compose_raw' => "services:\n  db:\n    image: postgres:16\n",
    ]);
    $this->application->forceFill(['uuid' => 'composeapplication0001'])->save();
    $this->database = ServiceDatabase::create([
        'application_id' => $this->application->id,
        'name' => 'db',
        'image' => 'postgres:16',
        'status' => 'exited',
    ]);
    $this->backup = new ScheduledDatabaseBackup;
    $this->backup->forceFill([
        'enabled' => true,
        'save_s3' => false,
        'frequency' => 'daily',
        'databases_to_backup' => 'appdb',
        'database_id' => $this->database->id,
        'database_type' => $this->database->getMorphClass(),
        'team_id' => $this->team->id,
    ])->save();
});

/**
 * The docker ps -a line of the database container of the test application, as reported by the
 * remote command. The backup job finds the container by these labels.
 */
function composeDatabaseContainersJson(): string
{
    return json_encode([
        'ID' => 'container123',
        'Image' => 'postgres:16',
        'Names' => ['/db-20260102T030405'],
        'Labels' => [
            'coolify.applicationUuid' => 'composeapplication0001',
            'coolify.pullRequestId' => '0',
            'coolify.name' => 'db-20260102T030405',
        ],
        'Status' => 'Up 2 hours',
    ]);
}

it('backs up a postgres database of a compose application found through its container labels', function () {
    $env = "POSTGRES_DB=appdb\nPOSTGRES_USER=app\nPOSTGRES_PASSWORD=secret";
    $commands = collect();
    Process::fake(function ($process) use ($commands, $env) {
        // Undo the quoting of the sh -c wrapper, so the assertions read the command as written.
        $script = str_replace("'\''", "'", remoteProcessScript($process));
        $commands->push($script);

        return Process::result(output: match (true) {
            str_contains($script, 'docker ps -a') => composeDatabaseContainersJson(),
            str_contains($script, 'du -b') => '128',
            str_contains($script, ' env') => $env,
            default => '',
        });
    });

    (new DatabaseBackupJob($this->backup->fresh()))->handle();

    $dump = $commands->first(fn (string $command) => str_contains($command, 'pg_dump'));
    expect($dump)->not->toBeNull()
        ->toContain('pg_dump --format=custom')
        ->toContain("'db-20260102T030405'")
        ->toContain("'appdb'");

    $execution = $this->backup->fresh()->executions()->first();
    expect($execution)->not->toBeNull()
        ->and($execution->status)->toBe('success')
        ->and($execution->size)->toBe(128);

    expect($this->database->fresh()->status)->toContain('running');
});

it('skips a compose application database backup while a deployment is in progress', function () {
    ApplicationDeploymentQueue::create([
        'application_id' => $this->application->id,
        'deployment_uuid' => 'deployment1',
        'status' => 'in_progress',
    ]);
    Process::fake(fn ($process) => Process::result(output: ''));

    (new DatabaseBackupJob($this->backup->fresh()))->handle();

    $execution = $this->backup->fresh()->executions()->first();
    expect($execution)->not->toBeNull()
        ->and($execution->status)->toBe('failed')
        ->and($execution->message)->toContain('a deployment of the application was in progress');
});

it('skips a compose application database backup that is no longer in the compose file', function () {
    $this->database->update(['is_removed_from_compose' => true]);
    Process::fake(fn ($process) => Process::result(output: ''));

    (new DatabaseBackupJob($this->backup->fresh()))->handle();

    $execution = $this->backup->fresh()->executions()->first();
    expect($execution)->not->toBeNull()
        ->and($execution->status)->toBe('failed')
        ->and($execution->message)->toContain('removed from the Docker Compose file');
});

it('skips a compose application database backup when the container is not on the server', function () {
    Process::fake(fn ($process) => Process::result(output: ''));

    (new DatabaseBackupJob($this->backup->fresh()))->handle();

    $execution = $this->backup->fresh()->executions()->first();
    expect($execution)->not->toBeNull()
        ->and($execution->status)->toBe('failed')
        ->and($execution->message)->toContain('was not found on the server');
});
