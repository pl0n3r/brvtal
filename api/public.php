<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/migration_reconcile.php';
require_once __DIR__ . '/../config/public_i18n.php';
require_once __DIR__ . '/../config/public_home.php';
require_once __DIR__ . '/../config/memory_relations.php';
require_once __DIR__ . '/../config/artist_collective_membership.php';
require_once __DIR__ . '/../config/artist_hero_framing.php';
require_once __DIR__ . '/../config/instagram_profile_photo.php';
require_once __DIR__ . '/../config/public_page.php';
require_once __DIR__ . '/public-archive.php';
require_once __DIR__ . '/public-related.php';
require_once __DIR__ . '/public-response.php';

/**
 * BRVTAL public read-only API.
 *
 * Deliberately exposes only public content and an allowlisted subset of
 * public site configuration. Never expose raw settings, analytics secrets,
 * custom code, admin configuration or credentials here.
 */

function brvtal_public_settings(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT setting_key, setting_value, is_json
         FROM settings
         WHERE setting_key IN ('site','social','appearance','theme.active')
            OR setting_key LIKE 'theme.%'
         ORDER BY setting_key"
    )->fetchAll();

    $raw = [];
    foreach ($rows as $row) {
        $value = (int)$row['is_json'] === 1
            ? json_decode((string)$row['setting_value'], true)
            : (string)$row['setting_value'];
        $raw[(string)$row['setting_key']] = $value;
    }

    $out = [];

    foreach (['site', 'social', 'appearance'] as $key) {
        if (array_key_exists($key, $raw)) {
            $out[$key] = $raw[$key];
        }
    }

    $active = is_string($raw['theme.active'] ?? null)
        ? trim((string)$raw['theme.active'])
        : 'core';

    if (!preg_match('/^[a-z0-9_-]{1,60}$/i', $active)) {
        $active = 'core';
    }

    $theme = $raw['theme.' . $active] ?? null;

    if (is_array($theme)) {
        $allowedThemeKeys = [
            'name',
            'slug',
            'branding',
            'colors',
            'typography',
            'navigation',
            'effects',
            'sound',
            'preloader',
            'responsive',
            'seo',
        ];

        $themeOut = [];
        foreach ($allowedThemeKeys as $key) {
            if (array_key_exists($key, $theme)) {
                $themeOut[$key] = $theme[$key];
            }
        }

        // Never expose tracking IDs, analytics configuration or arbitrary JS/CSS.
        unset($themeOut['analytics'], $themeOut['customCode']);
        $out['theme'] = $themeOut;
    }

    $site = is_array($out['site'] ?? null) ? $out['site'] : [];
    foreach (['hero_face', 'crowd', 'artists', 'nights', 'memories'] as $slot) {
        $field = 'c05_media_' . $slot;
        if (array_key_exists($field, $site) && !brvtal_c05_media_published($pdo, $site[$field])) {
            unset($site[$field]);
        }
    }
    if (isset($out['site']) && is_array($out['site'])) {
        $out['site'] = $site;
    }
    $out['i18n'] = brvtalPublicI18nPayload($site);

    return $out;
}

function brvtal_public_table_exists(PDO $pdo, string $table): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $st->execute([$table]);
    return (int)$st->fetchColumn() > 0;
}

function brvtal_public_column_exists(PDO $pdo, string $table, string $column): bool
{
    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?'
    );
    $st->execute([$table,$column]);
    return (int)$st->fetchColumn() > 0;
}

function brvtal_public_set_duration_schema_ready(PDO $pdo): bool
{
    // Public reads use the same physical contract as writes and reconciliation.
    // Missing or incompatible columns must never expose coerced duration values.
    $statement = $pdo->prepare(
        'SELECT DATA_TYPE, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS '
        . 'WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?'
    );
    $statement->execute(['sets_media', 'duration_seconds']);
    $column = $statement->fetch(PDO::FETCH_ASSOC);
    return brvtalMigrationDurationColumnMatches($column);
}

function brvtal_public_memories(PDO $pdo): array
{
    if (!brvtal_public_table_exists($pdo, 'memories')) {
        return [];
    }

    // Allow safe read-only operation while a pending deploy has not run the
    // explicit nullable-column migration yet; no YouTube item leaks pre-migration.
    $column = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='memories' AND COLUMN_NAME='youtube_id'");
    $hasYoutube = (int)$column->fetchColumn() === 1;
    $youtubeSelect = $hasYoutube ? 'm.youtube_id' : 'NULL AS youtube_id';
    $youtubeCoverGuard = $hasYoutube ? " AND (m.youtube_id IS NULL OR media.type='image')" : '';
    $rows = $pdo->query(
        "SELECT m.id,m.media_id,{$youtubeSelect},m.title,m.context,m.sort_order,
                media.type,media.file_path,media.mime_type,media.file_size,media.alt_text,media.created_at
         FROM memories m
         JOIN media ON media.id=m.media_id
         WHERE m.status='published'
           AND media.status='published'
           AND media.type IN ('image','video','audio'){$youtubeCoverGuard}
         ORDER BY m.sort_order ASC,m.id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$row) {
        $row['id'] = (int)$row['id'];
        $row['media_id'] = (int)$row['media_id'];
        $row['sort_order'] = (int)$row['sort_order'];
        $row['file_size'] = (int)$row['file_size'];
        // Tiles paint the light WebP variant; the original stays the link target.
        $row['display_path'] = $row['type'] === 'image'
            ? brvtal_public_media_variant((string)$row['file_path'], 'display')
            : null;
    }
    unset($row);
    return $rows ?: [];
}

function brvtal_public_releases(PDO $pdo): array
{
    if (!brvtal_public_table_exists($pdo, 'releases') || !brvtal_public_table_exists($pdo, 'release_artists')) {
        return [];
    }

    $releases = $pdo->query(
        "SELECT id,title,slug,release_type,catalog_number,release_date,description,seo_title,seo_description,artwork,
                spotify_url,soundcloud_url,bandcamp_url,youtube_url,beatport_url,
                featured,published_at,sort_order
         FROM releases
         WHERE status='published'
         ORDER BY sort_order ASC, featured DESC, COALESCE(release_date,'9999-12-31') DESC, id ASC"
    )->fetchAll();

    if (!$releases) {
        return [];
    }

    $artistRows = $pdo->query(
        "SELECT ra.release_id,ra.artist_id,ra.role,ra.sort_order,a.name,a.slug,a.photo
         FROM release_artists ra
         JOIN releases r ON r.id=ra.release_id
         JOIN artists a ON a.id=ra.artist_id
         WHERE r.status='published' AND a.status='published'
         ORDER BY ra.release_id,ra.sort_order,a.name"
    )->fetchAll();

    $byRelease = [];
    foreach ($artistRows as $artist) {
        $byRelease[(string)$artist['release_id']][] = $artist;
    }

    foreach ($releases as &$release) {
        $release['id'] = (int)$release['id'];
        $release['featured'] = (int)$release['featured'];
        $release['sort_order'] = (int)$release['sort_order'];
        $release['artists'] = $byRelease[(string)$release['id']] ?? [];
    }
    unset($release);

    return $releases;
}

function brvtal_public_blog(PDO $pdo): array
{
    foreach (['blog_posts','blog_tags','blog_post_tags','blog_post_relations'] as $table) {
        if (!brvtal_public_table_exists($pdo, $table)) return [];
    }
    if (!brvtal_public_column_exists($pdo, 'blog_posts', 'deleted_at')) return [];

    $posts = $pdo->query(
        "SELECT id,title,slug,excerpt,body,cover_image,seo_title,seo_description,
                featured,published_at,sort_order
         FROM blog_posts
         WHERE status='published' AND deleted_at IS NULL
         ORDER BY sort_order ASC, featured DESC, COALESCE(published_at,updated_at) DESC, id ASC"
    )->fetchAll();

    if (!$posts) return [];

    $tagRows = $pdo->query(
        "SELECT pt.post_id,t.id,t.name,t.slug
         FROM blog_post_tags pt
         JOIN blog_posts p ON p.id=pt.post_id
         JOIN blog_tags t ON t.id=pt.tag_id
         WHERE p.status='published' AND p.deleted_at IS NULL
         ORDER BY pt.post_id,t.name"
    )->fetchAll();
    $relationRows = $pdo->query(
        "SELECT r.post_id,r.related_type,r.related_id,r.sort_order
         FROM blog_post_relations r
         JOIN blog_posts p ON p.id=r.post_id
         WHERE p.status='published' AND p.deleted_at IS NULL
         ORDER BY r.post_id,r.sort_order,r.related_type,r.related_id"
    )->fetchAll();

    $tagsByPost = [];
    foreach ($tagRows as $tag) $tagsByPost[(string)$tag['post_id']][] = $tag;
    $relationsByPost = [];
    foreach ($relationRows as $relation) {
        $relation['related_id'] = (int)$relation['related_id'];
        $relation['sort_order'] = (int)$relation['sort_order'];
        $relationsByPost[(string)$relation['post_id']][] = $relation;
    }

    foreach ($posts as &$post) {
        $post['id'] = (int)$post['id'];
        $post['featured'] = (int)$post['featured'];
        $post['sort_order'] = (int)$post['sort_order'];
        $key = (string)$post['id'];
        $post['tags'] = $tagsByPost[$key] ?? [];
        $post['relations'] = $relationsByPost[$key] ?? [];
    }
    unset($post);
    return $posts;
}

function brvtal_public_json(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header($status >= 400
        ? 'Cache-Control: no-store'
        : 'Cache-Control: public, max-age=60, stale-while-revalidate=300');
    header('X-Content-Type-Options: nosniff');
    echo json_encode(
        brvtal_public_envelope($data, $status),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        header('Allow: GET');
        brvtal_public_json(['error' => 'METHOD_NOT_ALLOWED'], 405);
    }

    $pdo = db();
    $eventStatuses = brvtal_public_visible_event_statuses();
    $eventPlaceholders = brvtal_public_sql_placeholders($eventStatuses);

    // Public lifecycle states are visible; draft remains private. Past dates are
    // partitioned into archive below even if the editor has not manually finished them.
    $eventVisibilitySelect = brvtal_public_event_visibility_select($pdo);
    $eventsStatement = $pdo->prepare(
        "SELECT id,title,slug,event_date,archive_year,venue,city,description,seo_title,seo_description,skin,accent,
                cover_image,ticket_url,ticket_instructions,ticket_qr,featured,published_at,
                cancelled_at,finished_at,status,sort_order,{$eventVisibilitySelect}
         FROM events
         WHERE status IN ({$eventPlaceholders})
         ORDER BY event_date ASC, sort_order ASC, id ASC"
    );
    $eventsStatement->execute($eventStatuses);
    $allEvents = $eventsStatement->fetchAll();

    $artistMembership = brvtalArtistCollectiveMembershipSql($pdo);
    $artists = $pdo->query(
        "SELECT id,name,slug,bio,seo_title,seo_description,photo,instagram_url,soundcloud_url,website_url,
                {$artistMembership} AS is_collective_member,status,sort_order
         FROM artists
         WHERE status='published'
         ORDER BY sort_order ASC, name ASC"
    )->fetchAll();
    $artists = array_map(brvtalIgEnrichArtist(...), $artists);
    // Public cards use the same validated, defaulted framing as DISCADMIN.
    // Enrichment only adds bounded numeric fields; no raw settings are exposed.
    $artists = brvtalArtistHeroEnrich($pdo, $artists);

    // Keep public Sets readable before the additive duration migration lands.
    // Never invent a duration when the physical column does not exist.
    $setDurationProjection = brvtal_public_set_duration_schema_ready($pdo)
        ? 'CASE WHEN s.duration_seconds BETWEEN 1 AND 86400 THEN s.duration_seconds ELSE NULL END AS duration_seconds'
        : 'NULL AS duration_seconds';

    // Artist names are joined only when the related artist is public. Event titles
    // are resolved after lifecycle partitioning so a Set can never reveal a private event.
    $sets = $pdo->query(
        "SELECT s.id,s.title,s.slug,
                CASE WHEN a.id IS NULL THEN NULL ELSE s.artist_id END AS artist_id,
                s.event_id,s.platform,s.external_url,s.embed_url,s.cover_image,s.description,s.seo_title,s.seo_description,
                {$setDurationProjection},
                a.name AS artist_name,NULL AS event_title
         FROM sets_media s
         LEFT JOIN artists a ON a.id=s.artist_id AND a.status='published'
         WHERE s.status='published'
         ORDER BY s.sort_order ASC,s.created_at DESC"
    )->fetchAll();

    // Page publication/routing remains on the legacy English contract in this
    // foundation leaf. Its ES migration must be atomic across delivery, routes,
    // SEO, visibility, health/indexing and persisted data.
    $pages = $pdo->query(
        "SELECT id,title,slug,locale,content_json,seo_title,seo_description
         FROM pages
         WHERE status='published' AND locale='en'
         ORDER BY id DESC"
    )->fetchAll();

    $media = $pdo->query(
        "SELECT id,type,title,file_path,mime_type,file_size,alt_text,status,created_at
         FROM media
         WHERE status='published'
         ORDER BY id DESC"
    )->fetchAll();
    $memories = brvtal_public_memories($pdo);

    $ticketTypes = $pdo->query(
        "SELECT id,event_id,name,description,price,currency,external_url,
                payment_instructions,qr_image,status,available_from,available_until,sort_order
         FROM event_ticket_types
         WHERE status IN ('active','sold_out')
         ORDER BY event_id,sort_order,name"
    )->fetchAll();
    $ticketTypes = array_values(array_filter(
        $ticketTypes,
        static fn(array $ticket): bool => brvtal_public_ticket_type_is_available($ticket)
    ));

    $ticketsByEvent = [];
    foreach ($ticketTypes as $ticket) {
        $ticketsByEvent[(string)$ticket['event_id']][] = $ticket;
    }

    $lineupStatement = $pdo->prepare(
        "SELECT ea.event_id,ea.artist_id,ea.lineup_order,ea.role,
                a.name,a.slug,a.photo
         FROM event_artists ea
         JOIN artists a ON a.id=ea.artist_id
         JOIN events e ON e.id=ea.event_id
         WHERE e.status IN ({$eventPlaceholders})
           AND a.status='published'
         ORDER BY ea.event_id,ea.lineup_order,a.name"
    );
    $lineupStatement->execute($eventStatuses);
    $lineup = $lineupStatement->fetchAll();

    $lineupByEvent = [];
    foreach ($lineup as $item) {
        $lineupByEvent[(string)$item['event_id']][] = $item;
    }

    foreach ($allEvents as &$event) {
        $eventKey = (string)$event['id'];
        $event['ticket_types'] = $ticketsByEvent[$eventKey] ?? [];
        $event['lineup'] = $lineupByEvent[$eventKey] ?? [];
    }
    unset($event);

    $partition = brvtal_public_partition_events($allEvents);
    $events = $partition['active'];
    $archiveEvents = $partition['archive'];

    // Timetable storage is queried only for Events that already crossed the
    // canonical public visibility/lifecycle partition above.
    $publicEventIds = [];
    foreach (array_merge($events, $archiveEvents) as $publicEvent) {
        $eventId = (int)($publicEvent['id'] ?? 0);
        if ($eventId > 0) {
            $publicEventIds[$eventId] = $eventId;
        }
    }
    $publicEventIds = array_values($publicEventIds);

    $rawTimetableByEvent = [];
    if ($publicEventIds !== []) {
        $timetablePlaceholders = implode(',', array_fill(0, count($publicEventIds), '?'));
        $timetableStatement = $pdo->prepare(
            "SELECT t.id,t.event_id,t.artist_id,t.label,t.starts_at_utc,t.ends_at_utc,t.timezone,t.status,t.sort_order,"
                . "a.name AS artist_name,a.slug AS artist_slug,a.photo AS artist_image,a.status AS artist_status "
                . "FROM event_timetable_items t "
                . "LEFT JOIN artists a ON a.id=t.artist_id AND a.status='published' "
                . "WHERE t.event_id IN ({$timetablePlaceholders}) AND t.status='approved' "
                . "ORDER BY t.event_id,t.starts_at_utc,t.sort_order,t.id"
        );
        $timetableStatement->execute($publicEventIds);
        foreach ($timetableStatement->fetchAll() as $row) {
            $rawTimetableByEvent[(string)$row['event_id']][] = $row;
        }
    }

    $attachPublicTimetable = static function (array &$eventPool) use ($rawTimetableByEvent): void {
        foreach ($eventPool as &$event) {
            $eventKey = (string)$event['id'];
            $event['timetable'] = brvtalPublicEventTimetableRows($rawTimetableByEvent[$eventKey] ?? []);
        }
        unset($event);
    };
    $attachPublicTimetable($events);
    $attachPublicTimetable($archiveEvents);

    // Related IDs are sanitized against the final public entity pool. This prevents
    // a published Set from leaking the ID or title/name of a private Event or Artist.
    $sets = brvtal_public_sanitize_set_relations($sets, $artists, $events, $archiveEvents);

    // Deliver *only published* associated DJ names. The legacy single-artist
    // relation remains a safe fallback until the additive pivot migration is run.
    $setArtistsBySet = [];
    if ($sets !== []) {
        $tableProbe = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES "
            . "WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='set_artists'"
        );
        if ((int)$tableProbe->fetchColumn() === 1) {
            $setIds = array_map(static fn(array $set): int => (int)$set['id'], $sets);
            $marks = implode(',', array_fill(0, count($setIds), '?'));
            $linkStmt = $pdo->prepare(
                "SELECT sa.set_id,a.name FROM set_artists sa "
                . "JOIN artists a ON a.id=sa.artist_id AND a.status='published' "
                . "WHERE sa.set_id IN ({$marks}) ORDER BY sa.sort_order,sa.artist_id"
            );
            $linkStmt->execute($setIds);
            foreach ($linkStmt->fetchAll(PDO::FETCH_ASSOC) as $link) {
                $setArtistsBySet[(int)$link['set_id']][] = (string)$link['name'];
            }
        }
    }
    foreach ($sets as &$publicSet) {
        $names = $setArtistsBySet[(int)$publicSet['id']] ?? [];
        if ($names === [] && !empty($publicSet['artist_name'])) {
            $names = [(string)$publicSet['artist_name']];
        }
        $publicSet['artist_names'] = array_values($names);
        $publicSet['artist_name'] = $names === [] ? null : implode(', ', $names);
    }
    unset($publicSet);


    $archiveIds = [];
    foreach ($archiveEvents as $event) $archiveIds[(int)$event['id']] = true;

    $archiveSets = [];
    $setsByArchiveEvent = [];
    foreach ($sets as $set) {
        $eventId = (int)($set['event_id'] ?? 0);
        if ($eventId < 1 || !isset($archiveIds[$eventId])) continue;
        $archiveSets[] = $set;
        $setsByArchiveEvent[(string)$eventId][] = $set;
    }

    foreach ($archiveEvents as &$event) {
        $event['related_sets'] = $setsByArchiveEvent[(string)$event['id']] ?? [];
    }
    unset($event);

    $settings = brvtal_public_settings($pdo);
    $releases = brvtal_public_releases($pdo);
    $blog = brvtal_public_sanitize_blog_relations(
        brvtal_public_blog($pdo),
        $events,
        $archiveEvents,
        $artists,
        $sets,
        $releases
    );
    $memories = brvtal_public_attach_memory_relations(
        $pdo,
        $memories,
        $events,
        $archiveEvents,
        $artists,
        $sets,
        $releases
    );
    $relations = brvtal_public_add_memory_edges(
        brvtal_public_related_graph($events, $archiveEvents, $artists, $sets, $releases),
        $memories
    );

    $archive = [
        'events' => $archiveEvents,
        'sets' => $archiveSets,
        'years' => $partition['years'],
        'counts' => [
            'events' => count($archiveEvents),
            'sets' => count($archiveSets),
            'releases' => count($releases),
            'media' => count($media),
            'memories' => count($memories),
        ],
    ];

    $payload = [
        'events' => $events,
        'archive' => $archive,
        'artists' => $artists,
        'sets' => $sets,
        'releases' => $releases,
        'relations' => $relations,
        'blog' => $blog,
        'media' => $media,
        'memories' => $memories,
        'pages' => $pages,
        'settings' => $settings,
    ];

    $etag = brvtal_public_etag($payload);
    header('ETag: ' . $etag);

    if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }

    brvtal_public_json($payload);
} catch (Throwable $e) {
    if (function_exists('brvtal_log')) {
        brvtal_log('PUBLIC_API_ERROR', 'Public API failure', [
            'class' => $e::class,
            'message' => $e->getMessage(),
        ]);
    }

    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => false,
        'error' => 'INTERNAL_ERROR',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
