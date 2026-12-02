<?php
declare(strict_types=1);

/** The bridge is dormant until its own explicit privacy/activation decision. */
function brvtalFormsNotificationsEnabled(array $config): bool
{
    return ($config['forms']['notifications']['enabled'] ?? null) === true
        && ($config['forms']['notifications']['privacy_approved'] ?? null) === true;
}

/** Explicit configuration only; an unset flag preserves legacy delivery. */
function brvtal_contact_capture_policy(array $config): ?array
{
    $policy = $config['contact']['capture'] ?? null;
    if ($policy === null || (is_array($policy) && ($policy['enabled'] ?? false) === false)) return null;
    if (!is_array($policy) || ($policy['enabled'] ?? null) !== true
        || ($policy['privacy_approved'] ?? null) !== true
        || !is_int($policy['retention_days'] ?? null) || $policy['retention_days'] < 1
        || $policy['retention_days'] > 36500) {
        throw new RuntimeException('CONTACT_CAPTURE_UNAVAILABLE');
    }
    foreach (['notice_version', 'retention_policy_key'] as $field) {
        if (!is_string($policy[$field] ?? null) || !preg_match('/\A[a-zA-Z0-9_.-]{1,64}\z/', $policy[$field])) {
            throw new RuntimeException('CONTACT_CAPTURE_UNAVAILABLE');
        }
    }
    return $policy;
}

/** Accept a random browser intent, never the CAPTCHA token or a subject identifier. */
function brvtal_contact_capture_key(mixed $key): string
{
    if (!is_string($key) || !preg_match('/\A[a-f0-9]{32}\z/', $key)) {
        throw new InvalidArgumentException('CONTACT_INTENT_INVALID');
    }
    return hash('sha256', 'contact:' . $key, true);
}

/** Capture only the four fields already validated by the public contact endpoint. */
function brvtal_contact_capture(PDO $pdo, array $data, mixed $key, array $config): bool
{
    $policy = brvtal_contact_capture_policy($config);
    if ($policy === null || $pdo->inTransaction()) throw new RuntimeException('CONTACT_CAPTURE_UNAVAILABLE');
    $digest = brvtal_contact_capture_key($key);
    $limits = ['name' => [2,100], 'email' => [1,254], 'subject' => [2,140], 'message' => [10,5000]];
    $payload = [];
    foreach ($limits as $field => [$min, $max]) {
        $value = $data[$field] ?? null;
        if (!is_string($value) || strlen($value) > $max * 4 || preg_match('/\A.{' . $min . ',' . $max . '}\z/us', $value) !== 1
            || trim($value) === '' || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
            throw new InvalidArgumentException('CONTACT_INTENT_INVALID');
        }
        $payload[$field] = $value;
    }
    if (strlen($payload['email']) > 254 || !filter_var($payload['email'], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('CONTACT_INTENT_INVALID');
    }
    $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    // Native Contact keeps its established 5000-character limit; this is not a builder-authored form.
    $fields = [];
    foreach (['name'=>['Nombre','text'], 'email'=>['Email','email'], 'subject'=>['Asunto','text'], 'message'=>['Mensaje','textarea']] as $field => [$label,$type]) {
        $fields[] = ['id'=>$field,'order'=>count($fields)+1,'label'=>$label,'type'=>$type,
            'required'=>true,'max_length'=>$limits[$field][1]];
    }
    $definition = json_encode(['form_key'=>'contact', 'version_number'=>1, 'fields'=>$fields], JSON_THROW_ON_ERROR);
    $definitionDigest = hash('sha256', $definition, true);
    $entryId = random_bytes(16);
    $created = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $now = $created->format('Y-m-d H:i:s.u');
    $until = $created->modify('+' . $policy['retention_days'] . ' days')->format('Y-m-d H:i:s.u');
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO form_definition_versions VALUES ('contact',1,?,?,?) ON DUPLICATE KEY UPDATE form_key=form_key")
            ->execute([$definitionDigest,$definition,$now]);
        $version = $pdo->query("SELECT definition_sha256 FROM form_definition_versions WHERE form_key='contact' AND version_number=1 FOR UPDATE")->fetchColumn();
        if (!is_string($version) || !hash_equals($definitionDigest,$version)) throw new RuntimeException('CONTACT_CAPTURE_UNAVAILABLE');
        $fresh = brvtalFormEntryPersist($pdo, ['entry_id'=>$entryId,'form_key'=>'contact','version_number'=>1,
            'definition_sha256'=>$definitionDigest,'idempotency_digest'=>$digest,'payload_json'=>$json,
            'created_at_utc'=>$now,'purpose_key'=>'contact_capture','notice_version'=>$policy['notice_version'],
            'retention_policy_key'=>$policy['retention_policy_key'],'retention_until_utc'=>$until], [brvtalFormsNotificationsEnabled($config) ? 'contact_notify_bridge' : 'contact_notify']);
        $pdo->commit();
        return $fresh;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Called inside the transaction holding the immutable version/registry lock. */
function brvtalFormEntryPersist(PDO $pdo, array $entry, array $actions): bool
{
    $pdo->prepare("INSERT INTO form_entries (entry_id,form_key,version_number,definition_sha256,idempotency_digest,
        payload_json,created_at_utc,purpose_key,notice_version,retention_policy_key,retention_until_utc,state)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,'received') ON DUPLICATE KEY UPDATE entry_id=entry_id")
        ->execute(array_values($entry));
    $q = $pdo->prepare("SELECT * FROM form_entries WHERE form_key=? AND idempotency_digest=? FOR UPDATE");
    $q->execute([$entry['form_key'], $entry['idempotency_digest']]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    $conflict = $entry['form_key'] === 'contact' ? 'CONTACT_INTENT_CONFLICT' : 'FORM_INTENT_CONFLICT';
    if (!$row || $row['state'] === 'redacted' || (int)$row['version_number'] !== $entry['version_number']) throw new DomainException($conflict);
    foreach (['definition_sha256','payload_json','purpose_key','notice_version','retention_policy_key'] as $key) {
        if (!is_string($row[$key]) || !hash_equals($row[$key], $entry[$key])) throw new DomainException($conflict);
    }
    $fresh = hash_equals($entry['entry_id'], $row['entry_id']);
    if ($fresh) {
        $q = $pdo->prepare("INSERT INTO form_notification_intents VALUES (?,?,'pending',?)");
        foreach ($actions as $action) $q->execute([$row['entry_id'], $action, $entry['created_at_utc']]);
    } else {
        $q = $pdo->prepare("SELECT action_key FROM form_notification_intents WHERE entry_id=? ORDER BY action_key");
        $q->execute([$row['entry_id']]);
        $storedActions = $q->fetchAll(PDO::FETCH_COLUMN);
        // A retry across the cutover must keep the original delivery owner.
        $contactActions = [['contact_notify'], ['contact_notify_bridge']];
        $sameContactDelivery = $entry['form_key'] === 'contact'
            && in_array($storedActions, $contactActions, true) && in_array($actions, $contactActions, true);
        if ($storedActions !== $actions && !$sameContactDelivery) throw new RuntimeException('FORM_CAPTURE_UNAVAILABLE');
    }
    return $fresh;
}

function brvtalFormsCaptureEnabled(array $config): bool
{
    return ($config['forms']['public_submit_enabled'] ?? null) === true
        && ($config['forms']['privacy_approved'] ?? null) === true;
}

/** Server allowlist is tied to one version and approved immutable policy, never a client-supplied scope. */
function brvtalFormsPublished(PDO $pdo, array $config, string $id, int $version): array
{
    $approved = $config['forms']['public_submit_policies'][$id] ?? null;
    if (!brvtalFormsCaptureEnabled($config) || !is_array($approved)
        || !is_int($approved['retention_days'] ?? null) || $approved['retention_days'] < 1
        || $approved['retention_days'] > 36500) throw new RuntimeException('FORM_CAPTURE_UNAVAILABLE');
    $q = $pdo->prepare("SELECT r.form_key,r.state,r.published_version_number,v.definition_json,v.definition_sha256,
        p.notice_version,p.privacy_policy_json,p.delivery_policy_json FROM form_definition_registry r
        JOIN form_definition_versions v ON v.form_key=r.form_key AND v.version_number=r.published_version_number
        JOIN form_publication_policies p ON p.form_key=v.form_key AND p.version_number=v.version_number
        AND p.definition_sha256=v.definition_sha256 WHERE r.public_id=UNHEX(?)"
        . ($pdo->inTransaction() ? ' FOR UPDATE' : ''));
    $q->execute([$id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['state'] !== 'active' || (int)$row['published_version_number'] !== $version) throw new DomainException('FORM_VERSION_CONFLICT');
    if ($row['form_key'] === 'contact' || ($approved['version_number'] ?? null) !== $version
        || !hash_equals($row['definition_sha256'], hash('sha256', $row['definition_json'], true))) throw new RuntimeException('FORM_CAPTURE_UNAVAILABLE');
    require_once __DIR__ . '/form_schema.php';
    $definition = json_decode($row['definition_json'], true, 16, JSON_THROW_ON_ERROR);
    $policy = json_decode($row['privacy_policy_json'], true, 16, JSON_THROW_ON_ERROR);
    $delivery = json_decode($row['delivery_policy_json'], true, 16, JSON_THROW_ON_ERROR);
    try { $fields = brvtalFormSchemaValidate($definition); }
    catch (InvalidArgumentException) { throw new RuntimeException('FORM_CAPTURE_UNAVAILABLE'); }
    if ($definition['form_key'] !== $row['form_key'] || $definition['version_number'] !== $version
        || !is_array($policy) || count($policy) !== 5 || !brvtalFormSchemaCopy($policy['form_title'] ?? null, 120)
        || !brvtalFormSchemaCopy($policy['notice_text'] ?? null, 4000)
        || ($policy['notice_version'] ?? null) !== $row['notice_version']
        || !in_array($delivery, [['actions'=>[]], ['actions'=>['form_entry_received']]], true)) throw new RuntimeException('FORM_CAPTURE_UNAVAILABLE');
    foreach (['purpose_key','retention_policy_key','notice_version'] as $key) {
        if (!is_string($policy[$key] ?? null) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,63}\z/D', $policy[$key])
            || $policy[$key] !== ($approved[$key] ?? null)) throw new RuntimeException('FORM_CAPTURE_UNAVAILABLE');
    }
    $consent = array_filter($fields, static fn(array $f): bool => $f['type'] === 'consent'
        && $f['purpose'] === 'privacy' && $f['notice_version'] === $policy['notice_version']);
    if (count($consent) !== 1) throw new RuntimeException('FORM_CAPTURE_UNAVAILABLE');
    return [$definition, $row['definition_sha256'], $policy, $delivery['actions'], $approved['retention_days']];
}

/** Only an explicit synthetic RSVP fixture may receive a scoped entry. */
function brvtalFormsRsvpFixture(PDO $pdo, array $config): bool
{
    $base = (string)getenv('BRVTAL_TEST_DB_NAME');
    return ($config['forms']['rsvp_fixture'] ?? false) === true
        && getenv('BRVTAL_INTEGRATION_TESTS') === '1'
        && getenv('BRVTAL_TEST_DB_HOST') === '127.0.0.1'
        && preg_match('/^brvtal_test[a-zA-Z0-9_]*$/D', $base) === 1
        && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        && str_starts_with((string)$pdo->getAttribute(PDO::ATTR_CONNECTION_STATUS), '127.0.0.1 ')
        && stripos((string)$pdo->query('SELECT VERSION()')->fetchColumn(), 'MariaDB') !== false
        && preg_match('/^'.preg_quote($base,'/').'_submit_[0-9a-f]{8}$/D',
            (string)$pdo->query('SELECT DATABASE()')->fetchColumn()) === 1;
}

/** RSVP identity survives removal of the configuration row; redaction retains the opaque entry. */
function brvtalFormsRsvpHistory(PDO $pdo, string $id): bool
{
    $q = $pdo->prepare('SELECT r.entry_id FROM form_definition_registry d
        JOIN form_entries e ON e.form_key=d.form_key JOIN event_rsvp_entries r ON r.entry_id=e.entry_id
        WHERE d.public_id=UNHEX(?) LIMIT 1'.($pdo->inTransaction() ? ' FOR UPDATE' : ''));
    $q->execute([$id]);
    return $q->fetchColumn() !== false;
}

function brvtalFormsRsvpConfiguration(PDO $pdo, array $config, int $event): ?array
{
    if ($event < 1 || $event > 4294967295 || !brvtalFormsRsvpFixture($pdo,$config)) {
        throw new RuntimeException('FORM_CAPTURE_UNAVAILABLE');
    }
    $q = $pdo->prepare('SELECT LOWER(HEX(form_public_id)) AS public_id,capacity FROM event_rsvp_forms WHERE event_id=?');
    $q->execute([$event]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return $row ? ['public_id'=>$row['public_id'],'capacity'=>$row['capacity'] === null ? null : (int)$row['capacity']] : null;
}

/** Internal fixture-only writer. Null version unlinks the explicitly identified current form. */
function brvtalFormsRsvpConfigure(PDO $pdo, array $config, int $event, string $id, ?int $version, ?int $capacity): void
{
    if (!brvtalFormsRsvpFixture($pdo,$config)) throw new RuntimeException('FORM_CAPTURE_UNAVAILABLE');
    if ($pdo->inTransaction() || $event < 1 || $event > 4294967295 || !preg_match('/\A[a-f0-9]{32}\z/D',$id)
        || ($version !== null && ($version < 1 || $version > 4294967295))
        || ($capacity !== null && ($version === null || $capacity < 1 || $capacity > 4294967295))) {
        throw new InvalidArgumentException('FORM_PAYLOAD_INVALID');
    }
    $pdo->beginTransaction();
    try {
        if ($version !== null) {
            brvtalFormsPublished($pdo,$config,$id,$version);
        } else {
            // Allow removal of an unpublished link, but serialize with submissions on its registry row.
            $q = $pdo->prepare('SELECT form_key FROM form_definition_registry WHERE public_id=UNHEX(?) FOR UPDATE');
            $q->execute([$id]);
            if ($q->fetchColumn() === false) throw new DomainException('FORM_INTENT_CONFLICT');
        }
        $q = $pdo->prepare('SELECT id FROM events WHERE id=? FOR UPDATE');
        $q->execute([$event]);
        if ($q->fetchColumn() === false) throw new DomainException('FORM_INTENT_CONFLICT');
        $q = $pdo->prepare('SELECT LOWER(HEX(form_public_id)) FROM event_rsvp_forms WHERE event_id=? FOR UPDATE');
        $q->execute([$event]);
        $current = $q->fetchColumn();
        // Never replace another registry identity without an explicit safe unlink first.
        if ($current !== false && $current !== $id) throw new DomainException('FORM_INTENT_CONFLICT');
        if ($version === null) {
            if ($current === false) throw new DomainException('FORM_INTENT_CONFLICT');
            $q = $pdo->prepare('SELECT event_id FROM event_rsvp_forms WHERE form_public_id=UNHEX(?) AND event_id<>? LIMIT 1 FOR UPDATE');
            $q->execute([$id,$event]);
            // Without a second link or preserved history, removal would reopen generic submission.
            if ($q->fetchColumn() === false && !brvtalFormsRsvpHistory($pdo,$id)) {
                throw new DomainException('FORM_INTENT_CONFLICT');
            }
            $pdo->prepare('DELETE FROM event_rsvp_forms WHERE event_id=?')->execute([$event]);
        } else {
            $q = $pdo->prepare('SELECT COUNT(*) FROM event_rsvp_entries WHERE event_id=? FOR UPDATE');
            $q->execute([$event]);
            if ($capacity !== null && (int)$q->fetchColumn() > $capacity) throw new DomainException('FORM_RSVP_FULL');
            $pdo->prepare('INSERT INTO event_rsvp_forms (event_id,form_public_id,capacity) VALUES (?,UNHEX(?),?)
                ON DUPLICATE KEY UPDATE capacity=VALUES(capacity)')->execute([$event,$id,$capacity]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Registry/version lock precedes the event/config lock. No generic bypass for shared forms. */
function brvtalFormsRsvpContext(PDO $pdo, array $config, string $id, ?int $event): ?array
{
    $lock = $pdo->inTransaction() ? ' FOR UPDATE' : '';
    $tables = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME IN ('event_rsvp_forms','event_rsvp_entries') AND TABLE_TYPE='BASE TABLE'")->fetchColumn();
    if ($tables === 0 && $event === null && ($config['forms']['rsvp_fixture'] ?? false) === false) return null;
    if ($tables !== 2) throw new RuntimeException('FORM_CAPTURE_UNAVAILABLE');
    if ($event === null) {
        $q = $pdo->prepare('SELECT event_id FROM event_rsvp_forms WHERE form_public_id=UNHEX(?) LIMIT 1'.$lock);
        $q->execute([$id]);
        if ($q->fetchColumn() !== false || brvtalFormsRsvpHistory($pdo,$id)) throw new DomainException('FORM_INTENT_CONFLICT');
        return null;
    }
    if ($event < 1 || $event > 4294967295 || !brvtalFormsRsvpFixture($pdo,$config)) {
        throw new RuntimeException('FORM_CAPTURE_UNAVAILABLE');
    }
    require_once __DIR__.'/public_visibility.php';
    $visibility = brvtal_public_event_visibility_select($pdo);
    $q = $pdo->prepare("SELECT status,event_date,published_at,$visibility FROM events WHERE id=?".$lock);
    $q->execute([$event]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    // Direct-link RSVP is allowed for canonical unlisted events, never discovery.
    if (!$row || !in_array($row['visibility'], ['public', 'unlisted'], true)
        || !brvtal_public_event_allows_ticketing($row)
        || !brvtal_public_event_datetime($row['event_date'])) throw new DomainException('FORM_INTENT_CONFLICT');
    $q = $pdo->prepare('SELECT capacity FROM event_rsvp_forms WHERE event_id=? AND form_public_id=UNHEX(?)'.$lock);
    $q->execute([$event,$id]);
    $rsvp = $q->fetch(PDO::FETCH_ASSOC);
    if (!$rsvp) throw new DomainException('FORM_INTENT_CONFLICT');
    return $rsvp;
}

function brvtalFormsSubmit(PDO $pdo, array $config, string $id, int $version, string $key, string $raw, ?int $event = null): void
{
    if ($pdo->inTransaction() || !preg_match('/\A[a-f0-9]{32}\z/D', $id)
        || !preg_match('/\A[a-f0-9]{32}\z/D', $key)) throw new InvalidArgumentException('FORM_PAYLOAD_INVALID');
    $pdo->beginTransaction();
    try {
        [$definition,$digest,$policy,$actions,$days] = brvtalFormsPublished($pdo,$config,$id,$version);
        $rsvp = brvtalFormsRsvpContext($pdo,$config,$id,$event);
        $values = brvtalFormPayloadValidate($definition,$definition['form_key'],$version,$raw);
        foreach ($values as $value) if (is_string($value) && preg_match('~[<>]|(?:https?|javascript|data|vbscript|file):|//~iu', $value) !== 0) brvtalFormPayloadFail();
        $json = json_encode((object)$values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $entryId = random_bytes(16);
        $intent = hash('sha256','forms:'.$id.':'.$key.($event === null ? '' : ':rsvp:'.$event),true);
        $fresh = brvtalFormEntryPersist($pdo, ['entry_id'=>$entryId,'form_key'=>$definition['form_key'],
            'version_number'=>$version,'definition_sha256'=>$digest,'idempotency_digest'=>$intent,
            'payload_json'=>$json,'created_at_utc'=>$now->format('Y-m-d H:i:s.u'),'purpose_key'=>$policy['purpose_key'],
            'notice_version'=>$policy['notice_version'],'retention_policy_key'=>$policy['retention_policy_key'],
            'retention_until_utc'=>$now->modify('+'.$days.' days')->format('Y-m-d H:i:s.u')], $actions);
        if ($rsvp !== null) {
            if ($fresh) {
                $q = $pdo->prepare('SELECT COUNT(*) FROM event_rsvp_entries WHERE event_id=? FOR UPDATE');
                $q->execute([$event]);
                if ($rsvp['capacity'] !== null && (int)$q->fetchColumn() >= (int)$rsvp['capacity']) {
                    throw new DomainException('FORM_RSVP_FULL');
                }
                $pdo->prepare('INSERT INTO event_rsvp_entries (entry_id,event_id) VALUES (?,?)')->execute([$entryId,$event]);
            } else {
                $q = $pdo->prepare('SELECT r.event_id FROM form_entries e JOIN event_rsvp_entries r ON r.entry_id=e.entry_id
                    WHERE e.form_key=? AND e.idempotency_digest=? FOR UPDATE');
                $q->execute([$definition['form_key'],$intent]);
                if ((int)$q->fetchColumn() !== $event) throw new DomainException('FORM_INTENT_CONFLICT');
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
