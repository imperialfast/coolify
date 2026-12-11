<?php

use App\Models\Application;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceDatabase;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0]);
    $this->team = Team::factory()->create();
    $this->admin = User::factory()->create();
    $this->admin->teams()->attach($this->team, ['role' => 'admin']);
    $this->member = User::factory()->create();
    $this->member->teams()->attach($this->team, ['role' => 'member']);
    $this->otherUser = User::factory()->create();
    $this->otherUser->teams()->attach(Team::factory()->create(), ['role' => 'owner']);

    $this->server = Server::factory()->create(['team_id' => $this->team->id]);
    StandaloneDocker::withoutEvents(function () {
        $this->destination = StandaloneDocker::firstOrCreate(
            ['server_id' => $this->server->id, 'network' => 'coolify'],
            ['uuid' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'test-docker']
        );
    });
    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->application = Application::factory()->create([
        'name' => 'compose-app',
        'build_pack' => 'dockercompose',
        'team_id' => $this->team->id,
        'environment_id' => $this->project->environments()->first()->id,
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
    ]);
    $this->database = ServiceDatabase::create([
        'application_id' => $this->application->id,
        'name' => 'pg',
        'image' => 'postgres:16',
    ]);
});

test('an application-owned database delegates its abilities to the application policy', function () {
    expect($this->admin->can('view', $this->database))->toBeTrue()
        ->and($this->admin->can('update', $this->database))->toBeTrue()
        ->and($this->admin->can('delete', $this->database))->toBeTrue()
        ->and($this->admin->can('manageBackups', $this->database))->toBeTrue()
        ->and($this->admin->can('deploy', $this->database))->toBeTrue();
});

test('a team member can view and deploy, but not change the database', function () {
    expect($this->member->can('view', $this->database))->toBeTrue()
        ->and($this->member->can('deploy', $this->database))->toBeTrue()
        ->and($this->member->can('update', $this->database))->toBeFalse()
        ->and($this->member->can('delete', $this->database))->toBeFalse()
        ->and($this->member->can('manageBackups', $this->database))->toBeFalse();
});

test('a user of another team gets no abilities on the database', function () {
    expect($this->otherUser->can('view', $this->database))->toBeFalse()
        ->and($this->otherUser->can('update', $this->database))->toBeFalse()
        ->and($this->otherUser->can('manageBackups', $this->database))->toBeFalse();
});

test('a service-owned database keeps delegating to its service', function () {
    $service = Service::factory()->create([
        'environment_id' => $this->application->environment_id,
        'server_id' => $this->server->id,
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
        'docker_compose_raw' => "services:\n  postgres:\n    image: postgres:16\n",
    ]);
    $database = ServiceDatabase::create(['name' => 'postgres', 'service_id' => $service->id, 'image' => 'postgres:16']);

    expect($this->admin->can('view', $database))->toBeTrue()
        ->and($this->admin->can('manageBackups', $database))->toBeTrue()
        ->and($this->member->can('manageBackups', $database))->toBeFalse();
});

test('an orphan database without service or application is denied', function () {
    $orphan = new ServiceDatabase;
    $orphan->forceFill(['name' => 'orphan', 'image' => 'postgres:16']);

    expect($this->admin->can('view', $orphan))->toBeFalse()
        ->and($this->admin->can('update', $orphan))->toBeFalse()
        ->and($this->admin->can('manageBackups', $orphan))->toBeFalse();
});
