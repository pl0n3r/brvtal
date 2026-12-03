<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/admin_auth.php';
require_once __DIR__ . '/../config/memory_relations.php';
require_once __DIR__ . '/../config/indexnow.php';
require_once __DIR__ . '/../config/admin_activity.php';

brvtal_admin_require();
header('X-Content-Type-Options: nosniff');

function brvtal_memories_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function brvtal_memories_schema_ready(PDO $pdo): bool
{
    $st = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='memories'");
    return (int)$st->fetchColumn() === 1;
}

function brvtal_memories_youtube_schema_ready(PDO $pdo): bool
{
    $st = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='memories' AND COLUMN_NAME='youtube_id'");
    return (int)$st->fetchColumn() === 1;
}

/**
 * Accept only canonical YouTube URL forms; never accept arbitrary iframe URLs.
 * An empty input explicitly clears the association on edit.
 */
function brvtal_memories_youtube_id(mixed $value): ?string
{
    if ($value === null || $value === '') return null;
    if (!is_string($value)) throw new InvalidArgumentException('INVALID_YOUTUBE_URL');
    $url = trim($value);
    if ($url === '') return null;
    if (strlen($url) > 2048 || preg_match('/[\x00-\x20]/', $url)) {
        throw new InvalidArgumentException('INVALID_YOUTUBE_URL');
    }
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
        throw new InvalidArgumentException('INVALID_YOUTUBE_URL');
    }
    $host = strtolower((string)($parts['host'] ?? ''));
    $path = (string)($parts['path'] ?? '');
    $id = null;
    if (in_array($host, ['youtu.be', 'www.youtu.be'], true)) {
        if (preg_match('~^/([A-Za-z0-9_-]{11})/?$~D', $path, $match)) $id = $match[1];
    } elseif (in_array($host, ['youtube.com', 'www.youtube.com'], true)) {
        if ($path === '/watch') {
            parse_str((string)($parts['query'] ?? ''), $query);
            $id = $query['v'] ?? null;
        } elseif (preg_match('~^/(?:shorts|embed|live)/([A-Za-z0-9_-]{11})/?$~D', $path, $match)) {
            $id = $match[1];
        }
    }
    if (!is_string($id) || !preg_match('/\\A[A-Za-z0-9_-]{11}\\z/', $id)) {
        throw new InvalidArgumentException('INVALID_YOUTUBE_URL');
    }
    return $id;
}

function brvtal_memories_body(): array
{
    $raw = (string)file_get_contents('php://input');
    if ($raw === '') return $_POST;
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) brvtal_memories_json(['ok'=>false,'error'=>'INVALID_JSON'], 400);
    return $decoded;
}

function brvtal_memories_media(PDO $pdo, int $mediaId): ?array
{
    $st = $pdo->prepare('SELECT id,type,title,file_path,mime_type,file_size,alt_text,status,created_at FROM media WHERE id=? LIMIT 1');
    $st->execute([$mediaId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/** Public YouTube thumbnail for a validated 11-character video ID (fixed host, never fetched by the server). */
function brvtal_memories_youtube_thumbnail_url(string $youtubeId): string
{
    if (!preg_match('/\A[A-Za-z0-9_-]{11}\z/', $youtubeId)) {
        throw new InvalidArgumentException('INVALID_YOUTUBE_URL');
    }
    return 'https://i.ytimg.com/vi/' . $youtubeId . '/hqdefault.jpg';
}

/** True when a Media row is the automatic YouTube thumbnail of $youtubeId. */
function brvtal_memories_is_youtube_thumbnail(?string $filePath, ?string $youtubeId): bool
{
    return is_string($youtubeId) && $youtubeId !== '' && is_string($filePath)
        && preg_match('/\A[A-Za-z0-9_-]{11}\z/', $youtubeId) === 1
        && hash_equals(brvtal_memories_youtube_thumbnail_url($youtubeId), $filePath);
}

/**
 * Find or register the published external Media row that holds a YouTube
 * thumbnail, so a Memory can be created from a link alone. Must run inside
 * the caller's transaction; $audit receives the new Media row.
 */
function brvtal_memories_youtube_cover(PDO $pdo, string $youtubeId, callable $audit): int
{
    $url = brvtal_memories_youtube_thumbnail_url($youtubeId);
    $find = $pdo->prepare(
        "SELECT id FROM media WHERE file_path=? AND type='image' AND status='published' ORDER BY id ASC LIMIT 1"
    );
    $find->execute([$url]);
    $existing = $find->fetchColumn();
    if ($existing !== false) {
        return (int)$existing;
    }
    $insert = $pdo->prepare(
        'INSERT INTO media(type,title,file_path,mime_type,file_size,alt_text,status) VALUES(?,?,?,?,?,?,?)'
    );
    $insert->execute(['image', 'YouTube ' . $youtubeId, $url, 'image/jpeg', 0, 'Miniatura de YouTube', 'published']);
    $mediaId = (int)$pdo->lastInsertId();
    $row = brvtal_memories_media($pdo, $mediaId);
    $audit($mediaId, $row);
    return $mediaId;
}

/** A YouTube video may appear in Memories only once. */
function brvtal_memories_assert_youtube_free(PDO $pdo, int $coverId, int $memoryId = 0): void
{
    $st = $pdo->prepare('SELECT id FROM memories WHERE media_id=? AND id<>? LIMIT 1');
    $st->execute([$coverId, $memoryId]);
    if ($st->fetchColumn() !== false) {
        throw new InvalidArgumentException('YOUTUBE_ALREADY_CURATED');
    }
}

function brvtal_memories_record_cover(PDO $pdo): callable
{
    return static function (int $mediaId, ?array $row) use ($pdo): void {
        brvtal_activity_record($pdo, 'upload', 'media', $mediaId, null, $row, ['source' => 'memories_youtube']);
    };
}

function brvtal_memories_validate(PDO $pdo, array $input, ?array $existing = null): array
{
    $mediaId = (int)($input['media_id'] ?? $existing['media_id'] ?? 0);
    if ($mediaId < 1) throw new InvalidArgumentException('MEDIA_REQUIRED');

    $media = brvtal_memories_media($pdo, $mediaId);
    if (!$media) throw new InvalidArgumentException('MEDIA_NOT_FOUND');
    if (!in_array((string)$media['type'], ['image','video','audio'], true)) {
        throw new InvalidArgumentException('MEDIA_TYPE_NOT_ALLOWED');
    }
    $youtubeId = array_key_exists('youtube_url', $input)
        ? brvtal_memories_youtube_id($input['youtube_url'])
        : ($existing['youtube_id'] ?? null);
    if ($youtubeId !== null && (string)$media['type'] !== 'image') {
        throw new InvalidArgumentException('YOUTUBE_COVER_MUST_BE_IMAGE');
    }

    $status = strtolower(trim((string)($input['status'] ?? $existing['status'] ?? 'draft')));
    if (!in_array($status, ['draft','published'], true)) throw new InvalidArgumentException('INVALID_STATUS');
    if ($status === 'published' && (string)$media['status'] !== 'published') {
        throw new InvalidArgumentException('MEDIA_NOT_PUBLIC');
    }

    $title = mb_substr(trim((string)($input['title'] ?? $existing['title'] ?? $media['title'] ?? '')), 0, 180);
    if ($title === '') $title = mb_substr((string)($media['title'] ?? 'Memory'), 0, 180);
    $context = mb_substr(trim((string)($input['context'] ?? $existing['context'] ?? '')), 0, 320);
    $sortOrder = max(-100000, min(100000, (int)($input['sort_order'] ?? $existing['sort_order'] ?? 0)));

    return [
        'media_id'=>$mediaId,
        'youtube_id'=>$youtubeId,
        'title'=>$title,
        'context'=>$context !== '' ? $context : null,
        'status'=>$status,
        'sort_order'=>$sortOrder,
    ];
}

function brvtal_memories_validation_error(InvalidArgumentException $error): string
{
    return match ($error->getMessage()) {
        'MEDIA_REQUIRED','MEDIA_NOT_FOUND','MEDIA_TYPE_NOT_ALLOWED','INVALID_STATUS','MEDIA_NOT_PUBLIC',
        'INVALID_YOUTUBE_URL','YOUTUBE_COVER_MUST_BE_IMAGE','YOUTUBE_ALREADY_CURATED',
        'INVALID_MEMORY_RELATION','INVALID_MEMORY_RELATIONS','TOO_MANY_MEMORY_RELATIONS',
        'MEMORY_RELATION_NOT_FOUND','INVALID_MEMORY_ID' => $error->getMessage(),
        default => 'INVALID_REQUEST',
    };
}

function brvtal_memories_fetch(PDO $pdo, int $id): ?array
{
    $youtubeSelect = brvtal_memories_youtube_schema_ready($pdo) ? 'm.youtube_id' : 'NULL AS youtube_id';
    $st = $pdo->prepare(
        "SELECT m.id,m.media_id,{$youtubeSelect},m.title,m.context,m.status,m.sort_order,m.created_at,m.updated_at,
                media.type AS media_type,media.title AS media_title,media.file_path,media.mime_type,media.file_size,
                media.alt_text,media.status AS media_status
         FROM memories m
         JOIN media ON media.id=m.media_id
         WHERE m.id=? LIMIT 1"
    );
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) return null;
    $row['id'] = (int)$row['id'];
    $row['media_id'] = (int)$row['media_id'];
    $row['sort_order'] = (int)$row['sort_order'];
    $row['file_size'] = (int)$row['file_size'];
    $row['relations'] = brvtal_memory_load_relations($pdo, $id);
    return $row;
}

function brvtal_memories_list(PDO $pdo): array
{
    $youtubeSelect = brvtal_memories_youtube_schema_ready($pdo) ? 'm.youtube_id' : 'NULL AS youtube_id';
    $rows = $pdo->query(
        "SELECT m.id,m.media_id,{$youtubeSelect},m.title,m.context,m.status,m.sort_order,m.created_at,m.updated_at,
                media.type AS media_type,media.title AS media_title,media.file_path,media.mime_type,media.file_size,
                media.alt_text,media.status AS media_status
         FROM memories m
         JOIN media ON media.id=m.media_id
         ORDER BY m.sort_order ASC,m.id ASC"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $relationsByMemory = brvtal_memory_load_relations_batch(
        $pdo,
        array_column($rows, 'id')
    );

    return array_map(static function (array $row) use ($relationsByMemory): array {
        $row['id'] = (int)$row['id'];
        $row['media_id'] = (int)$row['media_id'];
        $row['sort_order'] = (int)$row['sort_order'];
        $row['file_size'] = (int)$row['file_size'];
        $row['relations'] = $relationsByMemory[$row['id']] ?? [];
        return $row;
    }, $rows);
}

function brvtal_memories_available(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT media.id,media.type,media.title,media.file_path,media.mime_type,media.file_size,media.alt_text,media.status,media.created_at,
                memories.id AS memory_id
         FROM media
         LEFT JOIN memories ON memories.media_id=media.id
         WHERE media.type IN ('image','video','audio')
         ORDER BY media.created_at DESC,media.id DESC"
    )->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static function (array $row): array {
        $row['id'] = (int)$row['id'];
        $row['memory_id'] = $row['memory_id'] === null ? null : (int)$row['memory_id'];
        $row['file_size'] = (int)$row['file_size'];
        return $row;
    }, $rows ?: []);
}

$pdo = db();
if (!brvtal_memories_schema_ready($pdo)) {
    brvtal_memories_json(['ok'=>false,'error'=>'MEMORIES_SCHEMA_MISSING'], 503);
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = strtolower(trim((string)($_GET['action'] ?? 'list')));
$id = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

try {
    if ($method === 'GET' && $action === 'list') {
        brvtal_memories_json([
            'ok'=>true,
            'data'=>brvtal_memories_list($pdo),
            'relations_ready'=>brvtal_memory_relations_ready($pdo),
        ]);
    }
    if ($method === 'GET' && $action === 'available') {
        brvtal_memories_json(['ok'=>true,'data'=>brvtal_memories_available($pdo)]);
    }
    if ($method === 'GET' && $action === 'catalog') {
        brvtal_memories_json([
            'ok'=>true,
            'data'=>brvtal_memory_relation_catalog($pdo),
            'relations_ready'=>brvtal_memory_relations_ready($pdo),
        ]);
    }

    if ($method === 'POST' && $action === 'create') {
        brvtal_admin_require_csrf();
        $input = brvtal_memories_body();
        $relationsProvided = array_key_exists('relations', $input);
        if ($relationsProvided && !brvtal_memory_relations_ready($pdo)) {
            brvtal_memories_json(['ok'=>false,'error'=>'MEMORY_RELATIONS_SCHEMA_MISSING'], 409);
        }
        $youtubeReady = brvtal_memories_youtube_schema_ready($pdo);
        // A YouTube link alone is enough: its thumbnail becomes the cover.
        $linkOnly = (int)($input['media_id'] ?? 0) < 1
            && brvtal_memories_youtube_id($input['youtube_url'] ?? null) !== null;
        if ($linkOnly && !$youtubeReady) {
            brvtal_memories_json(['ok'=>false,'error'=>'MEMORIES_YOUTUBE_MIGRATION_REQUIRED'], 503);
        }
        $data = [];
        if (!$linkOnly) {
            $data = brvtal_memories_validate($pdo, $input);
            if (!$youtubeReady && $data['youtube_id'] !== null) {
                brvtal_memories_json(['ok'=>false,'error'=>'MEMORIES_YOUTUBE_MIGRATION_REQUIRED'], 503);
            }
        }
        try {
            $pdo->beginTransaction();
            if ($linkOnly) {
                $youtubeId = (string)brvtal_memories_youtube_id($input['youtube_url']);
                $audit = brvtal_memories_record_cover($pdo);
                $input['media_id'] = brvtal_memories_youtube_cover($pdo, $youtubeId, $audit);
                brvtal_memories_assert_youtube_free($pdo, (int)$input['media_id']);
                if (trim((string)($input['title'] ?? '')) === '') {
                    $input['title'] = 'Video de YouTube';
                }
                $data = brvtal_memories_validate($pdo, $input);
            }
            $st = $pdo->prepare($youtubeReady
                ? 'INSERT INTO memories(media_id,youtube_id,title,context,status,sort_order) VALUES(?,?,?,?,?,?)'
                : 'INSERT INTO memories(media_id,title,context,status,sort_order) VALUES(?,?,?,?,?)');
            $params = [$data['media_id'],$data['title'],$data['context'],$data['status'],$data['sort_order']];
            if ($youtubeReady) array_splice($params, 1, 0, [$data['youtube_id']]);
            $st->execute($params);
            $createdId = (int)$pdo->lastInsertId();
            if ($relationsProvided) {
                brvtal_memory_replace_relations($pdo, $createdId, $input['relations']);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                brvtal_memories_json(['ok'=>false,'error'=>'MEDIA_ALREADY_CURATED'], 409);
            }
            throw $e;
        }
        if (($data['status'] ?? '') === 'published') {
            brvtalIndexNowNotifyHome($pdo);
        }
        brvtal_memories_json(['ok'=>true,'data'=>brvtal_memories_fetch($pdo, $createdId)], 201);
    }

    if ($method === 'PUT' && $action === 'update') {
        brvtal_admin_require_csrf();
        if ($id < 1) {
            brvtal_memories_json(['ok'=>false,'error'=>'MEMORY_ID_REQUIRED'], 422);
        }
        $existing = brvtal_memories_fetch($pdo, $id);
        if (!$existing) {
            brvtal_memories_json(['ok'=>false,'error'=>'MEMORY_NOT_FOUND'], 404);
        }
        $input = brvtal_memories_body();
        $relationsProvided = array_key_exists('relations', $input);
        if ($relationsProvided && !brvtal_memory_relations_ready($pdo)) {
            brvtal_memories_json(['ok'=>false,'error'=>'MEMORY_RELATIONS_SCHEMA_MISSING'], 409);
        }
        $youtubeProvided = array_key_exists('youtube_url', $input);
        $youtubeReady = brvtal_memories_youtube_schema_ready($pdo);
        $nextYoutubeId = $youtubeProvided ? brvtal_memories_youtube_id($input['youtube_url']) : null;
        // An automatic thumbnail follows its link: a new link brings its own thumbnail.
        $swapCover = $youtubeReady && $nextYoutubeId !== null
            && $nextYoutubeId !== ($existing['youtube_id'] ?? null)
            && brvtal_memories_is_youtube_thumbnail($existing['file_path'] ?? null, $existing['youtube_id'] ?? null)
            && (int)($input['media_id'] ?? $existing['media_id']) === (int)$existing['media_id'];
        $data = [];
        if (!$swapCover) {
            $data = brvtal_memories_validate($pdo, $input, $existing);
            if (!$youtubeReady && $data['youtube_id'] !== null) {
                brvtal_memories_json(['ok'=>false,'error'=>'MEMORIES_YOUTUBE_MIGRATION_REQUIRED'], 503);
            }
        }
        try {
            $pdo->beginTransaction();
            if ($swapCover) {
                $audit = brvtal_memories_record_cover($pdo);
                $input['media_id'] = brvtal_memories_youtube_cover($pdo, (string)$nextYoutubeId, $audit);
                brvtal_memories_assert_youtube_free($pdo, (int)$input['media_id'], $id);
                $data = brvtal_memories_validate($pdo, $input, $existing);
            }
            // An omitted YouTube field must not overwrite a concurrent edit with a stale value.
            $st = $pdo->prepare($youtubeReady && $youtubeProvided
                ? 'UPDATE memories SET media_id=?,youtube_id=?,title=?,context=?,status=?,sort_order=? WHERE id=?'
                : 'UPDATE memories SET media_id=?,title=?,context=?,status=?,sort_order=? WHERE id=?');
            $params = [$data['media_id'],$data['title'],$data['context'],$data['status'],$data['sort_order'],$id];
            if ($youtubeReady && $youtubeProvided) array_splice($params, 1, 0, [$data['youtube_id']]);
            $st->execute($params);
            if ($relationsProvided) {
                brvtal_memory_replace_relations($pdo, $id, $input['relations']);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                brvtal_memories_json(['ok'=>false,'error'=>'MEDIA_ALREADY_CURATED'], 409);
            }
            throw $e;
        }
        if (($existing['status'] ?? '') === 'published' || ($data['status'] ?? '') === 'published') {
            brvtalIndexNowNotifyHome($pdo);
        }
        brvtal_memories_json(['ok'=>true,'data'=>brvtal_memories_fetch($pdo, $id)]);
    }

    if ($method === 'DELETE') {
        brvtal_admin_require_csrf();
        if ($id < 1) {
            brvtal_memories_json(['ok'=>false,'error'=>'MEMORY_ID_REQUIRED'], 422);
        }
        $existing = brvtal_memories_fetch($pdo, $id);
        if (!$existing) {
            brvtal_memories_json(['ok'=>false,'error'=>'MEMORY_NOT_FOUND'], 404);
        }
        $pdo->prepare('DELETE FROM memories WHERE id=?')->execute([$id]);
        if (($existing['status'] ?? '') === 'published') {
            brvtalIndexNowNotifyHome($pdo);
        }
        brvtal_memories_json(['ok'=>true,'deleted_id'=>$id]);
    }

    header('Allow: GET, POST, PUT, DELETE');
    brvtal_memories_json(['ok'=>false,'error'=>'METHOD_NOT_ALLOWED'], 405);
} catch (InvalidArgumentException $e) {
    brvtal_memories_json(['ok'=>false,'error'=>brvtal_memories_validation_error($e)], 422);
} catch (Throwable $e) {
    if ($e instanceof RuntimeException && $e->getMessage() === 'MEMORY_RELATIONS_SCHEMA_MISSING') {
        brvtal_memories_json(['ok'=>false,'error'=>'MEMORY_RELATIONS_SCHEMA_MISSING'], 409);
    }
    if (function_exists('brvtal_log')) {
        brvtal_log('MEMORIES_ADMIN_ERROR', 'Memories admin API failure', ['class'=>$e::class]);
    }
    brvtal_memories_json(['ok'=>false,'error'=>'INTERNAL_ERROR'], 500);
}
