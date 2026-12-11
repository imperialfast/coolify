<?php

use App\Models\Application;
use App\Models\ApplicationPreview;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Server;
use App\Models\ServiceDatabase;
use App\Models\StandaloneDocker;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Production container names of compose applications end with the deployment time.
    $this->travelTo(CarbonImmutable::parse('2026-01-02 03:04:05'));
    $this->team = Team::factory()->create();
    $this->server = Server::factory()->create(['team_id' => $this->team->id, 'name' => 'compose-server', 'ip' => '10.0.0.1']);
    $this->destination = StandaloneDocker::where('server_id', $this->server->id)->first()
        ?? StandaloneDocker::factory()->create(['server_id' => $this->server->id]);
    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->environment = Environment::where('project_id', $this->project->id)->where('name', 'production')->first()
        ?? Environment::factory()->create(['project_id' => $this->project->id, 'name' => 'production']);

    $this->compose = <<<'COMPOSE'
services:
  db:
    image: postgres:16
    environment:
      POSTGRES_DB: appdb
      POSTGRES_USER: app
      POSTGRES_PASSWORD: secret
  web:
    image: nginx:stable
COMPOSE;
    $this->application = Application::factory()->create([
        'name' => 'compose-app',
        'build_pack' => 'dockercompose',
        'team_id' => $this->team->id,
        'environment_id' => $this->environment->id,
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
        'docker_compose_raw' => $this->compose,
        'git_branch' => 'main',
    ]);
    $this->application->forceFill(['uuid' => 'composeapplication0001'])->save();
});

function parseProduction(Application $application): void
{
    $application->fresh()->parse(commit: 'a44f1341b58d92a4e8c1f0e3d6b9a2c5f8e1d4b7');
}

it('creates a database row for a database service of a compose application on a production parse', function () {
    parseProduction($this->application);

    $databases = ServiceDatabase::where('application_id', $this->application->id)->get();
    expect($databases)->toHaveCount(1)
        ->and($databases->first()->name)->toBe('db')
        ->and($databases->first()->image)->toBe('postgres:16')
        ->and($databases->first()->is_removed_from_compose)->toBeFalse();
});

it('keeps the database row on repeated parses and updates a changed image', function () {
    parseProduction($this->application);
    parseProduction($this->application);
    expect(ServiceDatabase::where('application_id', $this->application->id)->count())->toBe(1);

    $this->application->docker_compose_raw = str_replace('postgres:16', 'postgres:17', $this->application->docker_compose_raw);
    $this->application->save();
    parseProduction($this->application);

    $database = ServiceDatabase::where('application_id', $this->application->id)->first();
    expect($database->image)->toBe('postgres:17');
});

it('marks the database removed when it disappears from the compose file, and unmarks it when it returns', function () {
    parseProduction($this->application);

    $database = ServiceDatabase::where('application_id', $this->application->id)->first();
    $this->application->docker_compose_raw = "services:
  web:
    image: nginx:stable
";
    $this->application->save();
    parseProduction($this->application);

    $database->refresh();
    expect($database->is_removed_from_compose)->toBeTrue();

    $this->application->docker_compose_raw = $this->compose;
    $this->application->save();
    parseProduction($this->application);

    $database->refresh();
    expect($database->is_removed_from_compose)->toBeFalse();
});

it('does not create database rows for a preview parse', function () {
    $preview = ApplicationPreview::create([
        'uuid' => 'composepreview00000001',
        'application_id' => $this->application->id,
        'pull_request_id' => 7,
        'pull_request_html_url' => 'https://github.com/example/repository/pull/7',
    ]);

    $this->application->fresh()->parse(pull_request_id: 7, preview_id: $preview->id, commit: 'a44f1341b58d92a4e8c1f0e3d6b9a2c5f8e1d4b7');

    expect(ServiceDatabase::where('application_id', $this->application->id)->count())->toBe(0);
});
