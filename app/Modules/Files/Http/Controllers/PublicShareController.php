<?php

declare(strict_types=1);

namespace App\Modules\Files\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Action;
use App\Modules\Audit\ActivityLogger;
use App\Modules\Files\Access\DownloadAllowance;
use App\Modules\Files\Delivery\StoredFileResponse;
use App\Modules\Files\Models\Category;
use App\Modules\Files\Models\File;
use App\Modules\Files\Models\ShareLink;
use App\Modules\Files\Preview\PreviewKind;
use App\Modules\Files\Preview\PreviewLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * The public, unauthenticated side of a share link: no Gate/policy is
 * involved (FilePolicy::view() requires a real User, so it auto-denies
 * guests) — the token itself, checked for expiry and download limit, is
 * the entire authorization.
 */
class PublicShareController extends Controller
{
    public function __construct(
        private readonly ActivityLogger $activity,
        private readonly DownloadAllowance $allowance,
        private readonly StoredFileResponse $bytes,
        private readonly PreviewLog $previews,
    ) {}

    public function show(string $token): InertiaResponse
    {
        $shareLink = ShareLink::query()->where('token', $token)->first();
        $file = $shareLink?->shareable;

        if ($shareLink === null || ! $file instanceof File) {
            return Inertia::render('share/show', ['status' => 'not_found']);
        }

        // The file's own expiry counts too, not just the link's: expires_at
        // is how access is revoked everywhere else (clients, public listing),
        // so a link outliving it would be a way around that revocation.
        if ($shareLink->isExpired() || $file->isExpired()) {
            return Inertia::render('share/show', ['status' => 'expired']);
        }

        // Two separate caps reach the same page: the link's own
        // max_downloads, and the file's. A visitor here has no account,
        // so the file's limit is measured against the whole file — see
        // DownloadAllowance.
        if ($shareLink->hasReachedLimit() || ! $this->allowance->allows($file, null)) {
            return Inertia::render('share/show', ['status' => 'limit_reached']);
        }

        $file->loadMissing('categories');

        return Inertia::render('share/show', [
            'status' => 'active',
            'file' => [
                'original_name' => $file->original_name,
                'size' => $file->size,
                // Only so the page can pick the right player for a preview
                // it has already been granted; it never decides anything
                // from this on its own.
                'mime_type' => $file->mime_type,
                // A share link is access to the file, so it shows the same
                // labels every other surface does — see the notice on
                // /categories, which promises exactly that.
                'categories' => $file->categories
                    ->map(fn (Category $category): array => [
                        'id' => $category->id, 'name' => $category->name, 'color' => $category->color,
                    ])->values()->all(),
            ],
            'preview_url' => $this->previewUrlFor($shareLink, $file, $token),
            'download_url' => route('share.download', $token),
        ]);
    }

    /**
     * Show the file in the browser instead of handing it over.
     *
     * Mirrors PublicGroupsController::preview, including the order the
     * guards run in, with one rule this surface adds — see
     * previewUrlFor() for why a link with a download limit has none.
     */
    public function preview(string $token): Response|RedirectResponse
    {
        $shareLink = ShareLink::query()->where('token', $token)->first();
        $file = $shareLink?->shareable;

        // The same redirect the download path answers with, rather than a
        // bare 404: whatever went wrong, share/show is the page that can
        // say which of expired, revoked or spent it was.
        if ($shareLink === null || ! $file instanceof File || $shareLink->isExpired() || $file->isExpired()) {
            return redirect()->route('share.show', $token);
        }

        if ($this->previewUrlFor($shareLink, $file, $token) === null) {
            return redirect()->route('share.show', $token);
        }

        // Debounced exactly as both other preview routes are, and for the
        // same reason: one visitor watching one video arrives here dozens
        // of times. Without a viewer to key on, PreviewLog keys on the IP.
        $this->previews->record(Action::ShareLinkPreviewed, $file, null);

        return $this->bytes->inline($file);
    }

    /**
     * Whether this link offers a preview at all — asked once, by both the
     * page that draws the button and the route that answers it, so the two
     * can never disagree about a file.
     *
     * The first rule is the link's own: previews are opted into per link,
     * by whoever creates it, in the same breath as the expiry date and the
     * download limit — so no global switch ever changes what links already
     * in circulation do.
     *
     * The max_downloads rule below looks redundant beside that, and is
     * not: ShareLinksController refuses to *create* a link with both, but
     * a guard that trusts every row to have been written by that one code
     * path is not a guard. A preview serves the whole file and moves no
     * counter. It cannot: on a local disk a <video> issues a long tail of
     * Range requests that each arrive here separately, while an S3 file is
     * fetched straight from a presigned URL this application never sees
     * again — so any count would mean wildly different things on two
     * installations of the same code. Offering one on a link that carries
     * `max_downloads` would therefore hand out unlimited copies of a file
     * whose whole point is that it is limited. So a limited link keeps the
     * download as the only way through, whatever its row happens to say.
     */
    private function previewUrlFor(ShareLink $shareLink, File $file, string $token): ?string
    {
        if (! $shareLink->allow_preview) {
            return null;
        }

        if (PreviewKind::forMime($file->mime_type) === null) {
            return null;
        }

        if ($shareLink->max_downloads !== null) {
            return null;
        }

        // The file's own limit still closes this door, exactly as it
        // closes the public listing's: a spent cap has to shut every way
        // of taking a copy or it shuts none.
        if (! $this->allowance->allows($file, null)) {
            return null;
        }

        return route('share.preview', $token);
    }

    public function download(string $token): Response|RedirectResponse
    {
        $shareLink = ShareLink::query()->where('token', $token)->first();
        $file = $shareLink?->shareable;

        if ($shareLink === null || ! $file instanceof File || $shareLink->isExpired() || $file->isExpired()) {
            return redirect()->route('share.show', $token);
        }

        // Before the link's counter moves, not after: a download refused
        // by the file's own limit must not spend one of the link's.
        if (! $this->allowance->allows($file, null)) {
            return redirect()->route('share.show', $token);
        }

        // Atomic: only increments if still under the limit, closing the
        // race between two simultaneous requests both passing the check.
        $incremented = ShareLink::query()
            ->whereKey($shareLink->id)
            ->where(fn ($query) => $query->whereNull('max_downloads')->orWhereColumn('downloads_count', '<', 'max_downloads'))
            ->increment('downloads_count');

        if ($incremented === 0) {
            return redirect()->route('share.show', $token);
        }

        $this->activity->log(Action::ShareLinkDownloaded, subject: $file);

        return $this->bytes->attachment($file);
    }
}
