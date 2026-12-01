<?php

use Rushing\Versioning\Contracts\VersionStore;
use Rushing\Versioning\Exceptions\VersionWriteRefused;
use Rushing\Versioning\Models\Version;
use Splicewire\Beam\Versioning\Tests\Fixtures\Note;
use Splicewire\Beam\Versioning\Tests\Fixtures\User;

beforeEach(function () {
    if (! class_exists(VersionWriteRefused::class)) {
        $this->markTestSkipped('The committed old versioning pin predates VersionWriteRefused; refusal proof uses fc003c72.');
    }
});

it('answers a vetoed store with a generic coded conflict and persists nothing', function () {
    $owner = User::create(['name' => 'Ada']);
    $note = Note::create(['title' => 'Original', 'owner_id' => $owner->id]);
    Note::saving(fn (Note $subject) => $subject->isDirty('head_version') ? false : null);

    $response = $this->actingAs($owner)->postJson("/api/notes/{$note->id}/versions");
    // assertExactJson compares decoded values, so JSON-escaped class names cannot hide a leak.
    $response->assertStatus(409)->assertExactJson([
        'success' => false,
        'message' => 'The version write was refused. No changes were saved.',
        'data' => null,
        'code' => 'version_write_refused',
    ]);
    expect($response->getContent())->not->toContain($note->id);
    expect(Version::count())->toBe(0)->and($note->fresh()->head_version)->toBeNull();
});

it('rolls back restored content when its new HEAD write is vetoed', function () {
    $owner = User::create(['name' => 'Ada']);
    $note = Note::create(['title' => 'Original', 'owner_id' => $owner->id]);
    $version = app(VersionStore::class)->snapshot($note);
    $note->update(['title' => 'Current']);
    Note::updating(fn (Note $subject) => $subject->isDirty('head_version') ? false : null);

    $response = $this->actingAs($owner)->postJson("/api/notes/{$note->id}/versions/v1/restore");
    // assertExactJson compares decoded values, so JSON-escaped class names cannot hide a leak.
    $response->assertStatus(409)->assertExactJson([
        'success' => false,
        'message' => 'The version write was refused. No changes were saved.',
        'data' => null,
        'code' => 'version_write_refused',
    ]);
    expect($response->getContent())->not->toContain($note->id);
    expect(Version::count())->toBe(1)->and($note->fresh()->head_version)->toBe($version->id)
        ->and($note->fresh()->title)->toBe('Current');
});

it('yields to a more specific host exception map before the generic renderer', function () {
    app(Illuminate\Contracts\Debug\ExceptionHandler::class)->map(
        VersionWriteRefused::class,
        fn (VersionWriteRefused $exception) => new class extends RuntimeException
        {
            public function render(): Illuminate\Http\JsonResponse
            {
                return new Illuminate\Http\JsonResponse(['code' => 'host_specific_refusal', 'message' => 'Host refusal.'], 422);
            }
        },
    );
    $owner = User::create(['name' => 'Ada']);
    $note = Note::create(['title' => 'Original', 'owner_id' => $owner->id]);
    Note::saving(fn (Note $subject) => $subject->isDirty('head_version') ? false : null);

    $this->actingAs($owner)->postJson("/api/notes/{$note->id}/versions")
        ->assertStatus(422)->assertExactJson(['code' => 'host_specific_refusal', 'message' => 'Host refusal.']);
    expect(Version::count())->toBe(0);
});
