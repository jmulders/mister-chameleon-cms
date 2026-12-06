<?php

use App\Http\Controllers\CalendarController;
use Illuminate\Support\Facades\Route;
use Statamic\Facades\Entry;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Contracts\Cache\LockTimeoutException;

// NOTE: The Live Preview bridge routes (/mc-live-preview + /mc-live-preview-data)
// now ship with the mister-chameleon/statamic addon (registered in its
// ServiceProvider), so they no longer live here. See the addon's routes/web.php.

// Route::statamic('example', 'example-view', [
//    'title' => 'Example'
// ]);

// ── Content calendar (Statamic CP add-on) ────────────────────────────────────
// Authenticated CP routes — Statamic's 'statamic.cp.authenticated' middleware
// ensures only logged-in CP users can access these.
Route::prefix('cp/calendar')
    ->middleware(['statamic.cp', 'statamic.cp.authenticated'])
    ->group(function () {
        Route::get('/',                          [CalendarController::class, 'index']);
        Route::get('/events',                    [CalendarController::class, 'events']);
        Route::get('/entries/{collection}',      [CalendarController::class, 'listEntries']);
        Route::post('/entry',                    [CalendarController::class, 'createEntry']);
        Route::patch('/entry/{col}/{id}',        [CalendarController::class, 'updateDate']);
        Route::delete('/entry/{col}/{id}/date',  [CalendarController::class, 'clearDate']);
    });

// ── POST /api/collections/{col}/entries ───────────────────────────────────
// Upsert an entry in the given collection.
//
// Loaded here (web.php) instead of api.php so Laravel's own bootstrap
// registers it reliably, regardless of Statamic's service provider behaviour.
// CSRF is exempt for api/* via bootstrap/app.php validateCsrfTokens(except:
// ['api/*']). The full /api/ prefix is required here because web.php routes
// have no automatic prefix, unlike api.php (which Statamic loads under /api).
//
// NOTE: The parameter is named {col} instead of {collection} to avoid
// triggering Statamic's RouteServiceProvider model binding, which intercepts
// any {collection} parameter on routes starting with api/ and attempts to
// resolve it from the Statamic collection store — causing a 404 when the
// collection handle is not yet registered as a content collection.
//
// Body: JSON object; must include either "slug" or "key" (used as slug).
// Creates a new entry or updates an existing one with the same slug.
// Returns the saved entry's data + id + slug.
Route::post('/api/collections/{col}/entries', function (Request $request, string $col) {
    // ── Write authentication ──────────────────────────────────────────────────
    // Only the Mister Chameleon platform may write entries. Set
    // MISTER_CHAMELEON_CMS_WRITE_TOKEN in this CMS's environment to the SAME value
    // as the platform's Statamic API key. The platform sends it as
    // "Authorization: Bearer <token>"; an "X-MC-Write-Token" header is also
    // accepted. Fails closed: no configured secret → 503; bad/missing token → 401.
    $expected = trim((string) env('MISTER_CHAMELEON_CMS_WRITE_TOKEN', ''));
    if ($expected === '') {
        return response()->json(['error' => 'Write route not configured'], 503);
    }
    $provided = trim(preg_replace('/^\s*Bearer\s+/i', '', (string) $request->header('Authorization', '')));
    if ($provided === '') {
        $provided = trim((string) $request->header('X-MC-Write-Token', ''));
    }
    if (! hash_equals($expected, $provided)) {
        return response()->json(['error' => 'Unauthorized'], 401);
    }

    $collection = $col;
    $body = $request->json()->all();

    // Derive slug from body: prefer explicit "slug", fall back to "key", then
    // generate a URL-safe slug from the title if neither is provided.
    $slug = isset($body['slug']) && $body['slug'] !== ''
        ? $body['slug']
        : (isset($body['key']) && $body['key'] !== ''
            ? Str::slug($body['key'], '-')
            : Str::slug($body['title'] ?? ('entry-' . time()), '-'));

    // One write per entry at a time. Two runs that wrote the same new page at
    // the same moment both found nothing and both created it, so a page ended
    // up three times (Mister Chameleon, 6 Dec 2026). The lock makes the second
    // writer wait, then find the entry the first one made, and update it.
    $lock = Cache::lock('mc-write:' . $collection . ':' . $slug, 30);
    try {
        $lock->block(15);
    } catch (LockTimeoutException $e) {
        return response()->json(['error' => 'This entry is being written, try again'], 409);
    }

    try {
    // Check whether an entry with this slug already exists (PHP filter because
    // Stache does not support ->where('slug', ...) reliably on custom fields).
    $all      = Entry::query()->where('collection', $collection)->get();
    $existing = $all->first(fn($e) => $e->slug() === $slug);

    if ($existing) {
        // Merge incoming data over existing data (upsert semantics).
        $merged = array_merge($existing->data()->all(), $body);
        unset($merged['slug'], $merged['id']); // slug is set separately
        $existing->data($merged)->save();
        $entry  = $existing;
        $status = 200;
    } else {
        // Create a new entry.
        $data = $body;
        unset($data['slug'], $data['id']); // slug is set separately
        $entry  = Entry::make()->collection($collection)->slug($slug)->data($data);
        $entry->save();
        $status = 201;
    }
    } finally {
        $lock->release();
    }

    $raw = $entry->data()->all();
    if (!array_key_exists('is_active', $raw)) {
        $raw['is_active'] = true;
    }

    return response()->json([
        'data' => array_merge($raw, [
            'id'   => $entry->id(),
            'slug' => $entry->slug(),
        ]),
    ], $status);
});
