<?php
declare(strict_types=1);

namespace Rookery\Controller;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Rookery\App;
use Rookery\Http\HttpError;
use Rookery\Http\Request;
use Rookery\Http\Response;
use Rookery\Http\Router;
use Rookery\Lists\Importer;
use Rookery\Lists\Lists;
use Rookery\Lists\Sharing;

/** Lists, items and steps for the signed-in user, and sharing lists with others. */
final class ListController
{
    private readonly Lists $lists;
    private readonly Sharing $sharing;

    public function __construct(private readonly App $app)
    {
        $this->lists = $app->lists();
        $this->sharing = $app->sharing($this->lists);
    }

    public function routes(Router $r): void
    {
        $r->add('GET', '/api/lists', $this->index(...));
        $r->add('GET', '/api/everything', $this->everything(...));
        $r->add('POST', '/api/search', $this->search(...));
        $r->add('POST', '/api/lists', $this->create(...));
        $r->add('POST', '/api/lists/reorder', $this->reorderLists(...));
        $r->add('GET', '/api/lists/{id}', $this->show(...));
        $r->add('PATCH', '/api/lists/{id}', $this->update(...));
        $r->add('DELETE', '/api/lists/{id}', $this->delete(...));
        $r->add('POST', '/api/lists/{id}/items', $this->addItem(...));
        $r->add('POST', '/api/lists/{id}/reorder', $this->reorderItems(...));
        $r->add('POST', '/api/lists/{id}/clear-completed', $this->clearCompleted(...));
        $r->add('DELETE', '/api/lists/{id}/items/{item}', $this->removeItem(...));
        $r->add('GET', '/api/lists/{id}/trash', $this->trash(...));
        $r->add('POST', '/api/lists/{id}/trash/{item}/restore', $this->restoreItem(...));
        $r->add('DELETE', '/api/lists/{id}/trash/{item}', $this->purgeItem(...));
        $r->add('DELETE', '/api/lists/{id}/trash', $this->emptyTrash(...));
        $r->add('GET', '/api/trash/lists', $this->trashedLists(...));
        $r->add('POST', '/api/lists/{id}/restore', $this->restoreList(...));
        $r->add('POST', '/api/lists/{id}/merge', $this->mergeList(...));
        $r->add('POST', '/api/lists/{id}/import', $this->import(...));
        $r->add('POST', '/api/lists/{id}/items/{item}/import-photo', $this->importPhoto(...));
        $r->add('POST', '/api/lists/{id}/items/{item}/move', fn (Request $q) => $this->moveOrCopy($q, false));
        $r->add('POST', '/api/lists/{id}/items/{item}/copy', fn (Request $q) => $this->moveOrCopy($q, true));
        $r->add('POST', '/api/lists/{id}/items/{item}/add-to', $this->addTo(...));
        $r->add('POST', '/api/lists/{id}/items/{item}/separate', $this->separate(...));
        $r->add('GET', '/api/lists/{id}/similar', $this->similar(...));
        $r->add('POST', '/api/lists/{id}/similar/merge', $this->mergeSimilar(...));
        $r->add('POST', '/api/lists/{id}/similar/different', $this->markDifferent(...));
        $r->add('POST', '/api/lists/{id}/similar/undo', $this->forgetDifferent(...));
        $r->add('POST', '/api/lists/{id}/items/{item}/use-instead', $this->useInstead(...));
        $r->add('PATCH', '/api/items/{item}', $this->updateItem(...));
        $r->add('POST', '/api/items/{item}/steps', $this->addStep(...));
        $r->add('POST', '/api/items/{item}/steps/reorder', $this->reorderSteps(...));
        $r->add('DELETE', '/api/items/{item}', $this->deleteStep(...));
        $r->add('POST', '/api/items/{item}/photos', $this->addPhoto(...));
        $r->add('GET', '/api/photos/{photo}', $this->showPhoto(...));
        $r->add('DELETE', '/api/photos/{photo}', $this->deletePhoto(...));
        // Sharing (v0.3)
        $r->add('GET', '/api/changes', $this->changes(...));
        $r->add('POST', '/api/lists/{id}/share', $this->share(...));
        $r->add('GET', '/api/lists/{id}/members', $this->members(...));
        $r->add('DELETE', '/api/lists/{id}/shares/{share}', $this->revokeShare(...));
        $r->add('DELETE', '/api/lists/{id}/members/{user}', $this->removeMember(...));
        $r->add('POST', '/api/lists/{id}/transfer', $this->transfer(...));
        $r->add('POST', '/api/list-shares/check', $this->checkShare(...));
        $r->add('POST', '/api/list-shares/accept', $this->acceptShare(...));
        $r->add('GET', '/api/notices', $this->notices(...));
        $r->add('POST', '/api/notices/{notice}/dismiss', $this->dismissNotice(...));
    }

    /** Signed-in user id for a write request (generous rate limit against runaway clients). */
    private function uid(Request $req): int
    {
        $uid = (int) $this->app->requireUser($req)['id'];
        $this->app->limiter->hit('api_write', (string) $uid, 600, 60);
        return $uid;
    }

    private function index(Request $req): Response
    {
        return Response::json(['lists' => $this->lists->forUser((int) $this->app->requireUser($req)['id'])]);
    }

    private function everything(Request $req): Response
    {
        return Response::json(['items' => $this->lists->everything((int) $this->app->requireUser($req)['id'])]);
    }

    /** POST (not GET) so search words never end up in web server access logs. */
    private function search(Request $req): Response
    {
        $uid = (int) $this->app->requireUser($req)['id'];
        $this->app->limiter->hit('search', (string) $uid, 120, 60);
        $q = $req->str('q', 200, false);
        if (strlen(trim($q)) < 2) {
            return Response::json(['results' => [], 'more' => false]);
        }
        return Response::json($this->lists->search($uid, $q));
    }

    private function create(Request $req): Response
    {
        $uid = $this->uid($req);
        $id = $this->lists->create($uid, $req->str('name', 200), $req->str('kind', 20, false) ?: 'normal');
        return Response::json(['list' => Lists::listView($this->lists->get($id, $uid))], 201);
    }

    private function show(Request $req): Response
    {
        $uid = (int) $this->app->requireUser($req)['id'];
        $list = $this->lists->get($req->intParam('id'), $uid);
        return Response::json(['list' => Lists::listView($list), 'items' => $this->lists->items($list, $uid)]);
    }

    private function update(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        $body = $req->json();
        $changes = array_intersect_key($body, array_flip(['name', 'sortMode', 'autoClearDays', 'kind', 'private', 'showInAll', 'hidden']));
        if (isset($changes['name']) && !is_string($changes['name'])) {
            throw HttpError::badRequest('Name must be text.');
        }
        // Unchanged values are fine for anyone (the Options form sends everything).
        foreach (Lists::OWNER_SETTINGS as $k) {
            $current = ['name' => $list['name'], 'autoClearDays' => $list['auto_clear_days'] !== null ? (int) $list['auto_clear_days'] : null,
                'kind' => $list['kind'], 'private' => (bool) $list['is_private']][$k];
            if (array_key_exists($k, $changes) && $changes[$k] !== $current) {
                Lists::requireOwner($list, $uid);
            }
        }
        $this->lists->update($list, $uid, $changes);
        return Response::json(['list' => Lists::listView($this->lists->get((int) $list['id'], $uid))]);
    }

    private function delete(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        Lists::requireOwner($list, $uid);
        $this->lists->delete($list);
        return Response::noContent();
    }

    private function reorderLists(Request $req): Response
    {
        $this->lists->reorderLists($this->uid($req), self::ids($req));
        return Response::noContent();
    }

    private function addItem(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        $r = $this->lists->addOrBump($list, $uid, Lists::itemFields($req->json(), true));
        $this->lists->touchItem($r['id']);
        // A brand-new item that looks like one already here: the app asks "Did you mean …?".
        $lookAlike = $r['existing'] || $r['linked'] ? null : $this->lists->lookAlike($list, $r['id']);
        return Response::json(['item' => $this->itemOn($list, $r['id'], $uid), 'existing' => $r['existing'], 'reopened' => $r['reopened'],
            'linked' => $r['linked'], 'lookAlike' => $lookAlike], $r['existing'] ? 200 : 201);
    }

    private function updateItem(Request $req): Response
    {
        $uid = $this->uid($req);
        $item = $this->lists->item($req->intParam('item'), $uid);
        $fields = Lists::itemFields($req->json(), false);
        $this->lists->updateItem($item, $uid, $fields);
        $this->lists->touchItem((int) $item['id']);
        $out = ['ok' => true, 'version' => (int) $this->lists->item((int) $item['id'], $uid)['version']];
        if (($fields['completed'] ?? false) === true) {
            $out['sameNameElsewhere'] = $this->lists->sameNameElsewhere($item, $uid);
        }
        if ($item['parent_id'] !== null) {
            // Tell the client whether the parent finished/re-opened as a result.
            $out['parentCompletedAt'] = $this->lists->item((int) $item['parent_id'], $uid)['completed_at'];
        }
        return Response::json($out);
    }

    private function addStep(Request $req): Response
    {
        $uid = $this->uid($req);
        $parent = $this->lists->item($req->intParam('item'), $uid);
        $id = $this->lists->addStep($parent, $uid, $req->str('title', 600));
        $this->lists->touchItem((int) $parent['id']);
        return Response::json(['step' => Lists::stepView($this->lists->item($id, $uid))], 201);
    }

    private function reorderSteps(Request $req): Response
    {
        $uid = $this->uid($req);
        $parent = $this->lists->item($req->intParam('item'), $uid);
        $this->lists->reorderSteps($parent, self::ids($req));
        $this->lists->touchItem((int) $parent['id']);
        return Response::noContent();
    }

    /** DELETE /api/items/{id} deletes a step. (Top-level items are removed per list.) */
    private function deleteStep(Request $req): Response
    {
        $uid = $this->uid($req);
        $step = $this->lists->item($req->intParam('item'), $uid);
        $this->lists->deleteStep($step);
        $this->lists->touchItem((int) $step['parent_id']);
        return Response::noContent();
    }

    /** Upload: raw JPEG body (the app shrinks and re-encodes photos before sending). */
    private function addPhoto(Request $req): Response
    {
        $uid = $this->uid($req);
        $this->app->limiter->hit('photo_upload', (string) $uid, 60, 3600);
        if (!str_starts_with((string) $req->header('content-type'), 'image/jpeg')) {
            throw HttpError::badRequest('Photos must be sent as JPEG.', 'bad_photo');
        }
        $item = $this->lists->item($req->intParam('item'), $uid);
        $photo = $this->lists->photos()->add($item, $uid, $req->rawBody());
        $this->lists->touchItem((int) $item['id']);
        return Response::json(['photo' => $photo], 201);
    }

    /** @return array<string, mixed> photo row the user may see (else 404) */
    private function photoFor(Request $req, int $uid): array
    {
        $photo = $this->lists->photos()->find($req->intParam('photo'));
        if ($photo === null) {
            throw HttpError::notFound();
        }
        $this->lists->item((int) $photo['item_id'], $uid); // access check (404 if not reachable)
        return $photo;
    }

    private function showPhoto(Request $req): Response
    {
        $uid = (int) $this->app->requireUser($req)['id'];
        $photo = $this->photoFor($req, $uid);
        $file = $this->lists->photos()->absolutePath((string) $photo['path']);
        $bytes = is_file($file) ? file_get_contents($file) : false;
        if ($bytes === false) {
            throw HttpError::notFound();
        }
        return new Response(200, $bytes, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline',
            // A photo id never changes content; cache privately in this browser only.
            'Cache-Control' => 'private, max-age=2592000, immutable',
        ]);
    }

    private function deletePhoto(Request $req): Response
    {
        $uid = $this->uid($req);
        $photo = $this->photoFor($req, $uid);
        $this->lists->photos()->delete($photo);
        $this->lists->touchItem((int) $photo['item_id']);
        return Response::noContent();
    }

    private function removeItem(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        $this->lists->removeFromList($list, $req->intParam('item'), $uid);
        $this->lists->touch((int) $list['id']);
        return Response::json(['trashed' => true, 'trashDays' => Lists::TRASH_DAYS]);
    }

    private function trash(Request $req): Response
    {
        $uid = (int) $this->app->requireUser($req)['id'];
        $list = $this->lists->get($req->intParam('id'), $uid);
        return Response::json(['list' => Lists::listView($list), 'trashDays' => Lists::TRASH_DAYS, 'items' => $this->lists->trash($list)]);
    }

    private function restoreItem(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        $this->lists->restoreItem($list, $req->intParam('item'));
        $this->lists->touch((int) $list['id']);
        return Response::json(['item' => $this->itemOn($list, $req->intParam('item'), $uid)]);
    }

    /** Permanently delete one trashed item now (owner only: it removes everyone's chance to restore). */
    private function purgeItem(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        Lists::requireOwner($list, $uid);
        if ($this->lists->purgeFromTrash($list, $req->intParam('item')) === 0) {
            throw HttpError::notFound('That item is not in the trash.');
        }
        return Response::noContent();
    }

    private function emptyTrash(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        Lists::requireOwner($list, $uid);
        return Response::json(['removed' => $this->lists->purgeFromTrash($list)]);
    }

    private function trashedLists(Request $req): Response
    {
        $uid = (int) $this->app->requireUser($req)['id'];
        return Response::json(['lists' => $this->lists->trashedLists($uid), 'trashDays' => Lists::TRASH_DAYS]);
    }

    private function restoreList(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid, includeTrashed: true);
        Lists::requireOwner($list, $uid);
        $this->lists->restoreList($list);
        return Response::json(['list' => Lists::listView($this->lists->get((int) $list['id'], $uid))]);
    }

    private function moveOrCopy(Request $req, bool $copy): Response
    {
        $uid = $this->uid($req);
        $from = $this->lists->get($req->intParam('id'), $uid);
        $to = $this->lists->get((int) ($req->json()['toListId'] ?? 0), $uid);
        $itemId = $req->intParam('item');
        // Moving takes an item off the list with no trash to restore it from, so on someone
        // else's shared list only copying is allowed.
        if (!$copy && (int) $from['owner_id'] !== $uid) {
            throw HttpError::forbidden(sprintf('Only %s can move things off this list. You can copy it instead.', $from['owner_name'] ?? 'the owner'), 'owner_only');
        }
        if ($copy) {
            $itemId = $this->lists->copy($from, $itemId, $to, $uid);
        } else {
            $this->lists->move($from, $itemId, $to, $uid);
        }
        $this->lists->touch((int) $from['id'], (int) $to['id']);
        return Response::json(['item' => $this->itemOn($to, $itemId, $uid)], $copy ? 201 : 200);
    }

    /** Merge this list into another one {intoListId}: its items move over, it goes to the trash. */
    private function mergeList(Request $req): Response
    {
        $uid = $this->uid($req);
        $from = $this->lists->get($req->intParam('id'), $uid);
        $into = $this->lists->get((int) ($req->json()['intoListId'] ?? 0), $uid);
        $problem = $this->lists->mergeProblem($from, $into, $uid);
        if ($problem !== null) {
            throw HttpError::badRequest($problem, 'cannot_merge');
        }
        $merged = $this->lists->mergeInto($from, $into);
        $n = $merged['moved'] + $merged['combined'];
        if ($n > 0 && (int) $into['owner_id'] !== $uid) {
            $this->sharing->notify((int) $into['owner_id'], sprintf('%s moved %d item(s) from their own list into "%s".',
                $this->sharing->displayName($uid), $n, $into['name']));
        }
        $this->app->audit->log('list.merged', $uid, $req, ['from' => (int) $from['id'], 'into' => (int) $into['id']] + $merged);
        return Response::json(['merged' => $merged, 'list' => Lists::listView($this->lists->get((int) $into['id'], $uid))]);
    }

    /**
     * Items from a file the person chose (e.g. a Microsoft To Do export), sent by the browser in
     * batches. Only into your own lists. Nothing here ever contacts another service.
     */
    private function import(Request $req): Response
    {
        $uid = $this->uid($req);
        $this->app->limiter->hit('import', (string) $uid, 300, 3600);
        $list = $this->lists->get($req->intParam('id'), $uid);
        Lists::requireOwner($list, $uid);
        if ($list['kind'] === 'staples') {
            throw HttpError::badRequest('Imports go onto a normal list. You can change it to staples in Options afterwards.', 'import_staples');
        }
        $items = $req->json()['items'] ?? null;
        if (!is_array($items) || !array_is_list($items)) {
            throw HttpError::badRequest('Nothing to import.', 'bad_import');
        }
        $r = (new Importer($this->app->db))->import($list, $uid, $items);
        $this->app->audit->log('list.imported', $uid, $req, ['list' => (int) $list['id']] + $r);
        return Response::json($r);
    }

    /**
     * A photo from a full-backup .zip, onto an item the import just brought in. Same checks as a normal
     * photo plus: your own list (like import), and a photo the item already has is skipped, so bringing
     * the same backup in twice doubles nothing. Its own, larger allowance: a backup can hold many photos.
     */
    private function importPhoto(Request $req): Response
    {
        $uid = $this->uid($req);
        $this->app->limiter->hit('photo_import', (string) $uid, 2000, 3600);
        if (!str_starts_with((string) $req->header('content-type'), 'image/jpeg')) {
            throw HttpError::badRequest('Photos must be sent as JPEG.', 'bad_photo');
        }
        $list = $this->lists->get($req->intParam('id'), $uid);
        Lists::requireOwner($list, $uid);
        $this->lists->assertOnList($list, $req->intParam('item'));
        $item = $this->lists->item($req->intParam('item'), $uid);
        $photo = $this->lists->photos()->add($item, $uid, $req->rawBody(), true);
        $duplicate = (bool) ($photo['duplicate'] ?? false);
        unset($photo['duplicate']);
        if (!$duplicate) {
            $this->lists->touchItem((int) $item['id']);
        }
        return Response::json(['photo' => $photo, 'duplicate' => $duplicate], $duplicate ? 200 : 201);
    }

    /** Staples "Add to…": copy onto a shopping list unless it is already there. */
    private function addTo(Request $req): Response
    {
        $uid = $this->uid($req);
        $from = $this->lists->get($req->intParam('id'), $uid);
        $to = $this->lists->get((int) ($req->json()['toListId'] ?? 0), $uid);
        if ((int) $from['id'] === (int) $to['id']) {
            throw HttpError::badRequest('Pick a different list.');
        }
        $r = $this->lists->addFromStaple($from, $req->intParam('item'), $to, $uid);
        $this->lists->touchItem($r['id']);
        $this->lists->touch((int) $from['id']);
        return Response::json(['status' => $r['status'], 'list' => ['id' => (int) $to['id'], 'name' => $to['name']], 'item' => $this->itemOn($to, $r['id'], $uid)], $r['status'] === 'added' ? 201 : 200);
    }

    private function separate(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        $id = $this->lists->separate($list, $req->intParam('item'), $uid);
        $this->lists->touch((int) $list['id']);
        $this->lists->touchItem($req->intParam('item')); // its other lists no longer show this one
        return Response::json(['item' => $this->itemOn($list, $id, $uid)]);
    }

    private function reorderItems(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        $this->lists->reorderItems($list, self::ids($req));
        $this->lists->touch((int) $list['id']);
        return Response::noContent();
    }

    // ------------------------------------------------------------------ similar items (anyone on the list)

    private function similar(Request $req): Response
    {
        $uid = (int) $this->app->requireUser($req)['id'];
        $this->app->limiter->hit('similar', (string) $uid, 120, 3600);
        $list = $this->lists->get($req->intParam('id'), $uid);
        return Response::json($this->lists->similar($list) + ['trashDays' => Lists::TRASH_DAYS]);
    }

    private function mergeSimilar(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        $body = $req->json();
        $keep = $body['keep'] ?? null;
        if (!is_int($keep)) {
            throw HttpError::badRequest('Pick the item to keep.', 'bad_similar');
        }
        $merged = $this->lists->mergeSimilar($list, $uid, $keep, self::pick($body['merge'] ?? []), self::pick($body['different'] ?? []));
        return Response::json(['merged' => $merged, 'item' => $this->itemOn($list, $keep, $uid)]);
    }

    /** "Did you mean Kibble?" → Use Kibble: the item just added goes to the trash, Kibble comes to the top. */
    private function useInstead(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        $instead = $req->json()['instead'] ?? null;
        if (!is_int($instead)) {
            throw HttpError::badRequest('Pick the item to use.', 'bad_similar');
        }
        $r = $this->lists->useInstead($list, $uid, $req->intParam('item'), $instead);
        $this->lists->touchItem($r['id']);
        $this->lists->touch((int) $list['id']);
        return Response::json(['item' => $this->itemOn($list, $r['id'], $uid), 'reopened' => $r['reopened']]);
    }

    private function markDifferent(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        $this->lists->markDifferent($list, $uid, self::pick($req->json()['ids'] ?? []));
        return Response::json(['ok' => true]);
    }

    private function forgetDifferent(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        $this->lists->forgetDifferent($list, $req->str('key', 64));
        return Response::json(['ok' => true]);
    }

    /**
     * Item ids picked on the similar-items screen.
     * @return list<int>
     */
    private static function pick(mixed $v): array
    {
        if (!is_array($v) || !array_is_list($v) || count($v) > Lists::SIMILAR_MAX_PICK) {
            throw HttpError::badRequest('Pick fewer items at a time.', 'bad_similar');
        }
        foreach ($v as $id) {
            if (!is_int($id) || $id <= 0) {
                throw HttpError::badRequest('Those items were not understood.', 'bad_similar');
            }
        }
        return $v;
    }

    private function clearCompleted(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        Lists::requireOwner($list, $uid);
        $n = $this->lists->clearCompleted($list, $uid);
        $this->lists->touch((int) $list['id']);
        return Response::json(['removed' => $n]);
    }

    // ------------------------------------------------------------------ sharing

    /** Cheap poll: change counters of my lists plus unread notices. */
    private function changes(Request $req): Response
    {
        $uid = (int) $this->app->requireUser($req)['id'];
        return Response::json(['lists' => $this->lists->revs($uid), 'notices' => count($this->sharing->notices($uid))]);
    }

    /** Owner makes a single-use share link (shown as a QR code too). */
    private function share(Request $req): Response
    {
        $uid = $this->uid($req);
        $this->app->limiter->hit('list_share', (string) $uid, 30, 3600);
        $list = $this->lists->get($req->intParam('id'), $uid);
        Lists::requireOwner($list, $uid);
        if ((bool) $list['is_private']) {
            throw HttpError::badRequest('This list is private 🔒. Turn that off in Options to share it.', 'list_private');
        }
        $s = $this->sharing->createShare($list, $uid);
        $link = $this->app->config->appUrl() . '/#/join-list/' . $s['token'];
        $this->app->audit->log('list.share_created', $uid, $req, ['list' => (int) $list['id'], 'share' => $s['id']]);
        $qr = (new QRCode(new QROptions(['outputBase64' => true, 'svgUseFillAttributes' => true])))->render($link);
        return Response::json(['link' => $link, 'qr' => $qr, 'expiresAt' => $s['expiresAt'], 'days' => Sharing::SHARE_DAYS], 201);
    }

    private function members(Request $req): Response
    {
        $uid = (int) $this->app->requireUser($req)['id'];
        $list = $this->lists->get($req->intParam('id'), $uid);
        $isOwner = (int) $list['owner_id'] === $uid;
        return Response::json([
            'members' => $this->sharing->members($list),
            'isOwner' => $isOwner,
            'shares' => $isOwner ? $this->sharing->pendingShares($list) : [],
        ]);
    }

    private function revokeShare(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        Lists::requireOwner($list, $uid);
        $this->sharing->revokeShare($list, $req->intParam('share'));
        $this->app->audit->log('list.share_revoked', $uid, $req, ['list' => (int) $list['id'], 'share' => $req->intParam('share')]);
        return Response::noContent();
    }

    /** The owner takes someone off the list, or a member leaves (their own id). */
    private function removeMember(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        $memberId = $req->intParam('user');
        if ($memberId !== $uid) {
            Lists::requireOwner($list, $uid);
        }
        $this->sharing->removeMember($list, $memberId, $uid);
        $this->app->audit->log($memberId === $uid ? 'list.left' : 'list.member_removed', $uid, $req, ['list' => (int) $list['id'], 'member' => $memberId]);
        return Response::noContent();
    }

    /** Owner hands the list to a member; with "leave": true they also leave it. */
    private function transfer(Request $req): Response
    {
        $uid = $this->uid($req);
        $list = $this->lists->get($req->intParam('id'), $uid);
        Lists::requireOwner($list, $uid);
        $body = $req->json();
        $to = $body['userId'] ?? null;
        if (!is_int($to)) {
            throw HttpError::badRequest('Choose who should get the list.');
        }
        $leave = ($body['leave'] ?? false) === true;
        $this->sharing->transfer($list, $to, $leave);
        $this->app->audit->log('list.transferred', $uid, $req, ['list' => (int) $list['id'], 'to' => $to, 'left' => $leave]);
        return Response::json(['left' => $leave]);
    }

    /** What a share link is for, before joining (signed-in users only). */
    private function checkShare(Request $req): Response
    {
        $uid = (int) $this->app->requireUser($req)['id'];
        $this->app->limiter->hit('list_share_check', (string) $uid, 60, 3600);
        $share = $this->sharing->findShare($req->str('token', 100));
        if ($share === null) {
            throw HttpError::notFound('This share link has expired or was already used. Ask for a new one.', 'share_invalid');
        }
        $alreadyOn = $this->sharing->isMember((int) $share['list_id'], $uid);
        return Response::json([
            'listName' => $share['list_name'], 'kind' => $share['list_kind'], 'ownerName' => $share['owner_name'],
            'alreadyOn' => $alreadyOn, 'listId' => (int) $share['list_id'],
            // Your own unshared list with the same name, which you may move into this one.
            'mergeCandidate' => $alreadyOn ? null
                : $this->lists->mergeCandidate($uid, (string) $share['list_name'], (string) $share['list_kind'], (int) $share['list_id']),
        ]);
    }

    private function acceptShare(Request $req): Response
    {
        $uid = $this->uid($req);
        $this->app->limiter->hit('list_share_check', (string) $uid, 60, 3600);
        $mergeFrom = $req->json()['mergeFrom'] ?? null;
        if ($mergeFrom !== null && !is_int($mergeFrom)) {
            throw HttpError::badRequest('Something went wrong. Please try again.', 'bad_merge');
        }
        // Join and (optionally) move your own same-name list in: all or nothing.
        [$r, $merged] = $this->app->db->transaction(function () use ($req, $uid, $mergeFrom) {
            $r = $this->sharing->accept($req->str('token', 100), $uid);
            if ($mergeFrom === null || $r['already']) {
                return [$r, null];
            }
            $to = $this->lists->get($r['listId'], $uid);
            $cand = $this->lists->mergeCandidate($uid, (string) $to['name'], (string) $to['kind'], (int) $to['id']);
            if ($cand === null || $cand['id'] !== $mergeFrom) {
                throw HttpError::badRequest('That list can no longer be moved in. Join without moving it.', 'bad_merge');
            }
            $merged = $this->lists->mergeInto($this->lists->get($mergeFrom, $uid), $to);
            if ($merged['moved'] + $merged['combined'] > 0) {
                $this->sharing->notify($r['ownerId'], sprintf('%s moved %d item(s) from their own list into "%s".',
                    $this->sharing->displayName($uid), $merged['moved'] + $merged['combined'], $to['name']));
            }
            return [$r, $merged];
        });
        if (!$r['already']) {
            $this->app->audit->log('list.joined', $uid, $req, ['list' => $r['listId'], 'owner' => $r['ownerId']]);
        }
        if ($merged !== null) {
            $this->app->audit->log('list.merged', $uid, $req, ['from' => $mergeFrom, 'into' => $r['listId']] + $merged);
        }
        return Response::json(['listId' => $r['listId'], 'listName' => $r['listName'], 'already' => $r['already'], 'merged' => $merged]);
    }

    private function notices(Request $req): Response
    {
        return Response::json(['notices' => $this->sharing->notices((int) $this->app->requireUser($req)['id'])]);
    }

    private function dismissNotice(Request $req): Response
    {
        $this->sharing->dismissNotice($this->uid($req), $req->intParam('notice'));
        return Response::noContent();
    }

    /**
     * @param array<string, mixed> $list
     * @return array<string, mixed>
     */
    private function itemOn(array $list, int $itemId, int $uid): array
    {
        foreach ($this->lists->items($list, $uid) as $item) {
            if ($item['id'] === $itemId) {
                return $item;
            }
        }
        throw HttpError::notFound();
    }

    /** @return list<int> */
    private static function ids(Request $req): array
    {
        $ids = $req->json()['ids'] ?? null;
        if (!is_array($ids) || count($ids) > Lists::MAX_ITEMS_PER_LIST) {
            throw HttpError::badRequest('Expected a list of ids.');
        }
        return array_values(array_map(fn ($v) => is_int($v) ? $v : throw HttpError::badRequest('Expected a list of ids.'), $ids));
    }
}
