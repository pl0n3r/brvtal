<?php
declare(strict_types=1);

function youtube_contract_assert(bool $condition, string $why): void
{
    if (!$condition) throw new RuntimeException('YOUTUBE MEMORY CONTRACT: ' . $why);
}
$root = dirname(__DIR__);
$api = (string)file_get_contents($root . '/api/memories.php');
$public = (string)file_get_contents($root . '/api/public.php');
$schema = (string)file_get_contents($root . '/database/schema.sql');
$migration = (string)file_get_contents($root . '/database/migration_memories_youtube_01.sql');

// Evaluate the exact production parser function without booting the protected admin endpoint.
$start = strpos($api, 'function brvtal_memories_youtube_id(');
$end = strpos($api, "\nfunction brvtal_memories_body(", $start === false ? 0 : $start);
youtube_contract_assert($start !== false && $end !== false, 'pure parser must be available');
eval(substr($api, $start, $end - $start));
$id = 'Ab3deF_90-x';
foreach ([
    "https://www.youtube.com/watch?v={$id}",
    "https://youtube.com/watch?v={$id}&t=30",
    "https://youtu.be/{$id}",
    "https://www.youtube.com/shorts/{$id}",
    "https://youtube.com/embed/{$id}",
    "https://www.youtube.com/live/{$id}?si=shareToken123",
] as $url) {
    youtube_contract_assert(brvtal_memories_youtube_id($url) === $id, 'approved YouTube form rejected: ' . $url);
}
foreach ([
    'https://youtube.com/watch?v=short',
    'https://youtu.be/Ab3deF_90-x00',
    'https://evil.example/watch?v=Ab3deF_90-x',
    'https://youtube.com.evil.example/watch?v=Ab3deF_90-x',
    'https://youtube.com/playlist?list=Ab3deF_90-x',
    'https://youtube.com/shorts/Ab3deF_90-x/extra',
    'https://youtube.com/live/Ab3deF_90-x/extra',
    'https://youtube.com@evil.example/watch?v=Ab3deF_90-x',
    'javascript:alert(1)',
    'http://youtube.com/watch?v=Ab3deF_90-x',
    'https://youtube.com/watch?v=<script>',
] as $url) {
    try {
        brvtal_memories_youtube_id($url);
        throw new RuntimeException('invalid URL accepted: ' . $url);
    } catch (InvalidArgumentException $expected) {
        youtube_contract_assert($expected->getMessage() === 'INVALID_YOUTUBE_URL', 'wrong invalid URL rejection');
    }
}
youtube_contract_assert(brvtal_memories_youtube_id('') === null, 'empty edit must clear the video');
youtube_contract_assert(brvtal_memories_youtube_id(null) === null, 'null input must stay nullable');
youtube_contract_assert(str_contains($schema, 'youtube_id CHAR(11) CHARACTER SET ascii COLLATE ascii_bin NULL'), 'schema has nullable ID');
youtube_contract_assert(str_contains($migration, 'ADD COLUMN IF NOT EXISTS youtube_id'), 'migration is replay-safe and additive');
youtube_contract_assert(!str_contains($migration, 'UPDATE memories') && !str_contains($migration, 'DELETE FROM'), 'migration leaves existing rows untouched');
youtube_contract_assert(str_contains($api, 'YOUTUBE_COVER_MUST_BE_IMAGE'), 'admin requires image cover for YouTube');
youtube_contract_assert(str_contains($api, 'brvtal_admin_require_csrf();'), 'admin mutation remains CSRF-protected');
youtube_contract_assert(str_contains($api, 'm.youtube_id'), 'admin retrieves associated YouTube ID');
youtube_contract_assert(str_contains($api, '$youtubeReady && $youtubeProvided'), 'omitted YouTube field must not be rewritten on update');
youtube_contract_assert(str_contains($public, 'm.youtube_id IS NULL OR media.type=\'image\''), 'public query hides invalid YouTube covers');
youtube_contract_assert(str_contains($public, "m.status='published'") && str_contains($public, "media.status='published'"), 'public query protects draft memories and covers');
youtube_contract_assert(str_contains($public, "'m.youtube_id'"), 'public query delivers only DB-controlled identifiers');

// Link-only memories: the server registers YouTube's thumbnail as a published external cover.
foreach (['brvtal_memories_youtube_thumbnail_url', 'brvtal_memories_is_youtube_thumbnail',
    'brvtal_memories_youtube_cover', 'brvtal_memories_assert_youtube_free', 'brvtal_memories_media'] as $fn) {
    $fnStart = strpos($api, "function {$fn}(");
    youtube_contract_assert($fnStart !== false, "{$fn} must exist");
    if (function_exists($fn)) continue;
    $fnEnd = strpos($api, "\n}\n", $fnStart);
    eval(substr($api, $fnStart, $fnEnd - $fnStart + 3));
}
youtube_contract_assert(
    brvtal_memories_youtube_thumbnail_url($id) === "https://i.ytimg.com/vi/{$id}/hqdefault.jpg",
    'thumbnail URL uses the fixed YouTube image host'
);
try {
    brvtal_memories_youtube_thumbnail_url('../../evil');
    throw new RuntimeException('thumbnail accepted an unvalidated ID');
} catch (InvalidArgumentException $expected) {
    youtube_contract_assert($expected->getMessage() === 'INVALID_YOUTUBE_URL', 'thumbnail rejects unvalidated IDs');
}
youtube_contract_assert(brvtal_memories_is_youtube_thumbnail("https://i.ytimg.com/vi/{$id}/hqdefault.jpg", $id), 'auto cover recognised');
youtube_contract_assert(!brvtal_memories_is_youtube_thumbnail('/uploads/media/a.jpg', $id), 'own image is not an auto cover');
youtube_contract_assert(!brvtal_memories_is_youtube_thumbnail("https://i.ytimg.com/vi/{$id}/hqdefault.jpg", 'Zz3deF_90-x'), 'cover of another video is not swapped');

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE media(id INTEGER PRIMARY KEY AUTOINCREMENT,type TEXT NOT NULL,title TEXT NOT NULL,file_path TEXT NOT NULL,mime_type TEXT,file_size INTEGER NOT NULL DEFAULT 0,alt_text TEXT,status TEXT NOT NULL DEFAULT 'published',created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec('CREATE TABLE memories(id INTEGER PRIMARY KEY AUTOINCREMENT,media_id INTEGER NOT NULL UNIQUE)');
$audited = [];
$audit = static function (int $mediaId, ?array $row) use (&$audited): void { $audited[] = [$mediaId, $row]; };
$cover = brvtal_memories_youtube_cover($pdo, $id, $audit);
$row = brvtal_memories_media($pdo, $cover);
youtube_contract_assert($row['type'] === 'image' && $row['status'] === 'published', 'auto cover is a published image');
youtube_contract_assert($row['file_path'] === "https://i.ytimg.com/vi/{$id}/hqdefault.jpg", 'auto cover points at the thumbnail');
youtube_contract_assert(count($audited) === 1 && $audited[0][0] === $cover && is_array($audited[0][1]), 'new cover is audited once');
youtube_contract_assert(brvtal_memories_youtube_cover($pdo, $id, $audit) === $cover && count($audited) === 1, 'same video reuses its cover without a second row');
youtube_contract_assert((int)$pdo->query('SELECT COUNT(*) FROM media')->fetchColumn() === 1, 'no duplicate Media rows');
brvtal_memories_assert_youtube_free($pdo, $cover);
$pdo->prepare('INSERT INTO memories(media_id) VALUES(?)')->execute([$cover]);
$memoryId = (int)$pdo->lastInsertId();
brvtal_memories_assert_youtube_free($pdo, $cover, $memoryId);
try {
    brvtal_memories_assert_youtube_free($pdo, $cover);
    throw new RuntimeException('duplicate YouTube memory accepted');
} catch (InvalidArgumentException $expected) {
    youtube_contract_assert($expected->getMessage() === 'YOUTUBE_ALREADY_CURATED', 'repeated video is rejected in Spanish-mapped code');
}
youtube_contract_assert(str_contains($api, "'YOUTUBE_ALREADY_CURATED'"), 'repeated video code reaches the admin');
youtube_contract_assert(str_contains($api, '$linkOnly'), 'create accepts a YouTube link without media_id');
youtube_contract_assert(str_contains($api, "throw new InvalidArgumentException('MEDIA_REQUIRED')"), 'no file and no link is still rejected');
youtube_contract_assert(
    str_contains($public, "brvtal_public_media_variant((string)\$row['file_path'], 'display')")
        && str_contains($public, "\$row['display_path']"),
    'public Memories publish the light display variant for image tiles'
);
$adminModules = (string)file_get_contents($root . '/discadmin/admin-modules.js');
youtube_contract_assert(
    preg_match('~const selfReporting = [^;]*/api/memories\.php~s', $adminModules) === 1,
    'Memories errors are reported once, in Spanish, by the editor itself'
);
fwrite(STDOUT, "YouTube memory validation, migration and publication contracts passed.\n");
