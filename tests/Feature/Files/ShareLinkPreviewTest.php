<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Action;
use App\Modules\Audit\ActivityLog;
use App\Modules\Files\Models\File;
use App\Modules\Files\Models\ShareLink;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

/**
 * Showing a file in the browser through a share link, rather than only
 * handing it over.
 *
 * Opted into per link, by whoever creates it, in the same breath as the
 * expiry date and the download limit — not by a global switch, so nothing
 * an operator flips ever changes what links already in circulation do.
 */
beforeEach(function () {
    Storage::fake('files');

    // EnsureSetupIsComplete sends every guest to /setup until staff exist.
    $this->staff = User::factory()->create();
});

function previewableSharedFile(array $attributes = []): File
{
    return File::factory()->create(array_merge([
        'uploaded_by' => test()->staff->id,
        'name' => 'Report',
        'original_name' => 'report.pdf',
        'path' => '2026/07/'.Str::uuid()->toString().'.pdf',
        'mime_type' => 'application/pdf',
        'size' => 1024,
    ], $attributes));
}

function linkTo(File $file, array $attributes = []): ShareLink
{
    return ShareLink::query()->create(array_merge([
        'shareable_type' => $file->getMorphClass(),
        'shareable_id' => $file->id,
        'token' => Str::random(32),
    ], $attributes));
}

// ---------------------------------------------------------------- the happy path

test('a visitor previews a file shared by link, and it is logged as its own action', function () {
    $file = previewableSharedFile();
    $link = linkTo($file, ['allow_preview' => true]);

    $this->get(route('share.preview', $link->token))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'inline; filename="report.pdf"')
        ->assertHeader('X-Accel-Redirect', '/protected-files/'.$file->path);

    expect(ActivityLog::query()->where('action', Action::ShareLinkPreviewed)->where('subject_id', $file->id)->exists())->toBeTrue()
        // Previewing is not taking: neither counter may move.
        ->and(ActivityLog::query()->where('action', Action::ShareLinkDownloaded)->exists())->toBeFalse()
        ->and($link->refresh()->downloads_count)->toBe(0);
});

test('the page offers the preview it is allowed to, and the download beside it', function () {
    $file = previewableSharedFile();
    $link = linkTo($file, ['allow_preview' => true]);

    $this->get("/s/{$link->token}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('share/show')
        ->where('status', 'active')
        ->where('file.mime_type', 'application/pdf')
        ->where('preview_url', route('share.preview', $link->token))
        ->where('download_url', route('share.download', $link->token)));
});

// ------------------------------------------------------------- opting in, per link

test('a link previews nothing unless its creator asked for one', function () {
    // The default, and the rule: offering to show the file is a widening
    // of the link only its creator can weigh.
    $file = previewableSharedFile();

    $this->actingAs($this->staff)
        ->post(route('files.share-links.store', $file), [])
        ->assertRedirect();

    $link = ShareLink::query()->latest('id')->firstOrFail();

    expect($link->allow_preview)->toBeFalse();

    $this->get("/s/{$link->token}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('preview_url', null));

    $this->get(route('share.preview', $link->token))->assertRedirect(route('share.show', $link->token));
});

test('the creator opts in when creating the link, and the page honours it', function () {
    $file = previewableSharedFile();

    $this->actingAs($this->staff)
        ->post(route('files.share-links.store', $file), ['allow_preview' => true])
        ->assertRedirect();

    $link = ShareLink::query()->latest('id')->firstOrFail();

    expect($link->allow_preview)->toBeTrue();

    $this->get("/s/{$link->token}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('preview_url', route('share.preview', $link->token)));
});

// -------------------------------------------------- what a download limit means

/**
 * The rule the checkbox lives next to.
 *
 * A preview serves the whole file and moves no counter — it cannot, since
 * a local <video> arrives as a long tail of Range requests while an S3
 * file is fetched from a presigned URL this application never sees. So a
 * link that carries max_downloads would be handing out unlimited copies
 * of a file whose whole point is that it is limited.
 */
test('a link cannot be created with both a limit and a preview', function () {
    $file = previewableSharedFile();

    $this->actingAs($this->staff)
        ->post(route('files.share-links.store', $file), [
            'max_downloads' => 5,
            'allow_preview' => true,
        ])
        ->assertSessionHasErrors('allow_preview');

    expect(ShareLink::query()->count())->toBe(0);
});

test('a row carrying both anyway still previews nothing', function () {
    // The route does not trust every row to have come through store():
    // written directly, exactly what a guard has to survive.
    $file = previewableSharedFile();
    $link = linkTo($file, ['allow_preview' => true, 'max_downloads' => 5]);

    $this->get("/s/{$link->token}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('status', 'active')
        ->where('preview_url', null));

    $this->get(route('share.preview', $link->token))->assertRedirect(route('share.show', $link->token));

    expect(ActivityLog::query()->where('action', Action::ShareLinkPreviewed)->exists())->toBeFalse();
});

test("the file's own download limit closes the preview too", function () {
    // Same rule the public listing applies: a spent cap has to shut every
    // way of taking a copy, or it shuts none.
    $file = previewableSharedFile(['download_limit' => 1]);
    $link = linkTo($file, ['allow_preview' => true]);

    ActivityLog::query()->create([
        'actor_id' => null,
        'actor_name' => null,
        'actor_type' => null,
        'action' => Action::ShareLinkDownloaded,
        'subject_type' => $file->getMorphClass(),
        'subject_id' => $file->id,
        'subject_name' => $file->name,
        'created_at' => now(),
    ]);

    $this->get(route('share.preview', $link->token))->assertRedirect(route('share.show', $link->token));
});

// ------------------------------------------------------------- what it will show

test('a type no browser plays gets no preview', function () {
    $file = previewableSharedFile([
        'original_name' => 'archive.zip',
        'mime_type' => 'application/zip',
    ]);
    $link = linkTo($file, ['allow_preview' => true]);

    $this->get("/s/{$link->token}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('preview_url', null));

    $this->get(route('share.preview', $link->token))->assertRedirect(route('share.show', $link->token));
});

// ------------------------------------------------------- expiry, revocation, noise

test('an expired link previews nothing', function () {
    $file = previewableSharedFile();
    $link = linkTo($file, ['allow_preview' => true, 'expires_at' => now()->subDay()]);

    $this->get(route('share.preview', $link->token))->assertRedirect(route('share.show', $link->token));
});

test('an expired file previews nothing, even through a link that has not expired', function () {
    $file = previewableSharedFile(['expires_at' => now()->subDay()]);
    $link = linkTo($file, ['allow_preview' => true]);

    $this->get(route('share.preview', $link->token))->assertRedirect(route('share.show', $link->token));
});

test('an unknown token previews nothing', function () {
    $this->get(route('share.preview', 'does-not-exist'))->assertRedirect(route('share.show', 'does-not-exist'));
});

test('replaying a preview logs it once, not once per request', function () {
    // One deliberate act, which a browser turns into a long tail of Range
    // requests — debounced by PreviewLog exactly as both other preview
    // routes are.
    $file = previewableSharedFile();
    $link = linkTo($file, ['allow_preview' => true]);

    foreach (range(1, 5) as $ignored) {
        $this->get(route('share.preview', $link->token))->assertOk();
    }

    expect(ActivityLog::query()->where('action', Action::ShareLinkPreviewed)->where('subject_id', $file->id)->count())
        ->toBe(1);
});

test('an externally stored file is previewed from a presigned url, inline', function () {
    Storage::fake('files_external');
    Storage::disk('files_external')->buildTemporaryUrlsUsing(
        fn (string $path, $expiration, array $options) => 'https://storage.example.test/'.$path.'?disposition='.urlencode($options['ResponseContentDisposition'] ?? '')
    );

    $file = previewableSharedFile(['disk' => 'files_external']);
    $link = linkTo($file, ['allow_preview' => true]);

    $response = $this->get(route('share.preview', $link->token));

    $response->assertRedirect();
    $response->assertHeaderMissing('X-Accel-Redirect');

    // The disposition has to survive into the signed URL, or an object
    // store hands the browser a download instead of something to play.
    expect(urldecode((string) $response->headers->get('Location')))->toContain('inline; filename="report.pdf"');
});
