<?php

use App\Models\Application;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\ScheduledDatabaseBackup;
use App\Models\ScheduledDatabaseBackupExecution;
use App\Models\Server;
use App\Models\ServiceDatabase;
use App\Models\StandaloneDocker;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0]);
    $this->team = Team::factory()->create();
    $this->server = Server::factory()->create(['team_id' => $this->team->id, 'ip' => '10.0.0.1']);
    $this->destination = StandaloneDocker::where('server_id', $this->server->id)->first()
        ?? StandaloneDocker::factory()->create(['server_id' => $this->server->id]);
    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->environment = Environment::where('project_id', $this->project->id)->where('name', 'production')->first()
        ?? Environment::factory()->create(['project_id' => $this->project->id, 'name' => 'production']);
    $this->application = Application::factory()->create([
        'name' => 'compose-app',
        'build_pack' => 'dockercompose',
        'team_id' => $this->team->id,
        'environment_id' => $this->environment->id,
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
    ]);
    $this->database = ServiceDatabase::create([
        'application_id' => $this->application->id,
        'name' => 'db',
        'image' => 'postgres:16',
    ]);
    $this->backup = ScheduledDatabaseBackup::create([
        'team_id' => $this->team->id,
        'enabled' => true,
        'save_s3' => false,
        'frequency' => 'daily',
        'databases_to_backup' => 'appdb',
        'database_id' => $this->database->id,
        'database_type' => $this->database->getMorphClass(),
    ]);
});

function runningExecution(ScheduledDatabaseBackup $backup, int $minutesAgo = 0): ScheduledDatabaseBackupExecution
{
    $execution = new ScheduledDatabaseBackupExecution;
    $execution->forceFill([
        'scheduled_database_backup_id' => $backup->id,
        'status' => 'running',
        'database_name' => 'appdb',
    ])->save();
    if ($minutesAgo > 0) {
        $execution->created_at = now()->subMinutes($minutesAgo);
        $execution->save();
    }

    return $execution;
}

it('reports a database backup as in progress while its execution is running', function () {
    runningExecution($this->backup);

    expect($this->application->hasDatabaseBackupInProgress())->toBeTrue();
});

it('does not report a backup as in progress without an execution', function () {
    expect($this->application->hasDatabaseBackupInProgress())->toBeFalse();
});

it('does not report a backup as in progress when the execution is finished', function () {
    runningExecution($this->backup)->update(['status' => 'success']);

    expect($this->application->hasDatabaseBackupInProgress())->toBeFalse();
});

it('does not report a backup as in progress when the execution is older than the timeout window', function () {
    runningExecution($this->backup, minutesAgo: 400); // window = max(timeout * 2, 7200) = 2 hours

    expect($this->application->hasDatabaseBackupInProgress())->toBeFalse();
});

it('counts the running executions of every database of the application', function () {
    $otherDatabase = ServiceDatabase::create([
        'application_id' => $this->application->id,
        'name' => 'other',
        'image' => 'postgres:16',
    ]);
    $otherBackup = ScheduledDatabaseBackup::create([
        'team_id' => $this->team->id,
        'enabled' => true,
        'save_s3' => false,
        'frequency' => 'daily',
        'databases_to_backup' => 'otherdb',
        'database_id' => $otherDatabase->id,
        'database_type' => $otherDatabase->getMorphClass(),
    ]);
    runningExecution($otherBackup);

    expect($this->application->hasDatabaseBackupInProgress())->toBeTrue();
});
