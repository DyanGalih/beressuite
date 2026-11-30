<?php

use App\Models\Note;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $user = User::find(1);
    $this->withHeaders([
        'company' => $user->companies()->first()->id,
    ]);
    Sanctum::actingAs(
        $user,
        ['*']
    );
});

test('retrieve notes', function () {
    $company = \App\Models\Company::first();
    Note::factory()->count(3)->create(['company_id' => $company->id]);

    $response = getJson('/api/v1/notes')->assertStatus(200);

    expect($response->json('data'))->not->toBeEmpty();
    expect($response->json('data.0.company'))->not->toBeNull();
});

test('create note', function () {
    $note = Note::factory()->raw();

    $response = postJson('/api/v1/notes', $note)->assertStatus(201);

    expect($response->json('data.company'))->not->toBeNull();
    $this->assertDatabaseHas('notes', $note);
});

test('retrieve note', function () {
    $note = Note::factory()->create();

    $response = getJson("/api/v1/notes/{$note->id}")
        ->assertStatus(200);

    expect($response->json('data.company'))->not->toBeNull();
});

test('update note', function () {
    $note = Note::factory()->create();

    $data = Note::factory()->raw();

    $response = putJson("/api/v1/notes/{$note->id}", $data)
        ->assertStatus(200);

    expect($response->json('data.company'))->not->toBeNull();
    $this->assertDatabaseHas('notes', $data);
});

test('delete note', function () {
    $note = Note::factory()->create();

    deleteJson("/api/v1/notes/{$note->id}")
        ->assertStatus(200)
        ->assertJson([
            'success' => true,
        ]);

    $this->assertModelMissing($note);
});
