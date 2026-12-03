<?php
declare(strict_types=1);

const BRVTAL_PRIVACY_FACTORY_SHA = '64e30344a1cd56e6d849552fd46ef13d2d0ecd24';
const BRVTAL_PRIVACY_PLACEHOLDER = '[COMPLETAR POR EL DUEÑO]';

/** Assert one privacy-contract invariant or fail closed. */
function privacy_expect(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "PRIVACY-AS-CODE CONTRACT FAILED: {$message}\n");
        exit(1);
    }
}

/** Read one repository file required by the privacy contract. */
function privacy_text(string $relative): string
{
    $value = file_get_contents(__DIR__ . '/../' . $relative);
    privacy_expect(is_string($value), 'missing ' . $relative);
    return $value;
}

/** @return array<string,mixed> */
function privacy_data(): array
{
    try {
        $decoded = json_decode(privacy_text('datos.yml'), true, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        privacy_expect(false, 'datos.yml must be canonical JSON/YAML: ' . $exception->getMessage());
    }
    privacy_expect(is_array($decoded), 'datos.yml root must be an object');
    return $decoded;
}

/** @return array<string,mixed> */
function privacy_treatment(array $data, string $id): array
{
    foreach (($data['treatments'] ?? []) as $row) {
        if (is_array($row) && ($row['id'] ?? null) === $id) return $row;
    }
    privacy_expect(false, 'missing treatment ' . $id);
}

$data = privacy_data();
privacy_expect(($data['version'] ?? null) === 1, 'data-map version must be 1');
privacy_expect(($data['project'] ?? null) === 'pl0n3r/brvtal', 'project must be pl0n3r/brvtal');
privacy_expect(($data['phase'] ?? null) === 'construccion', 'phase must remain construccion');
privacy_expect(
    ($data['controller'] ?? null) === [
        'name' => BRVTAL_PRIVACY_PLACEHOLDER,
        'identifier' => BRVTAL_PRIVACY_PLACEHOLDER,
        'address' => BRVTAL_PRIVACY_PLACEHOLDER,
        'rights_email' => BRVTAL_PRIVACY_PLACEHOLDER,
    ],
    'controller identity must remain owner placeholders during construction'
);

$expectedIds = [
    'admin_activity',
    'admin_identity',
    'admin_password',
    'admin_password_reset',
    'admin_recovery_codes',
    'admin_recovery_delivery',
    'admin_session',
    'admin_totp',
    'admin_totp_pending',
    'auth_password_rate_limit',
    'auth_totp_rate_limit',
    'contact_capture',
    'contact_delivery',
    'contact_rate_limit',
    'form_entry_management',
    'form_public_capture',
    'form_public_rate_limit',
    'form_rsvp_association',
    'internal_analytics_events',
    'legacy_admin_activity_ip',
    'marketing_consent',
    'privacy_controller_contact',
    'public_gtm_measurement',
    'sentry_php_error_telemetry',
    'staff_access_metadata',
    'staff_contact',
    'staff_identity',
    'ticket_buyer_account',
    'ticket_buyer_authentication',
    'ticket_event_notice_authorization',
    'ticket_mail_delivery',
    'ticket_order_payment',
    'ticket_recovery_consent_grant',
    'ticket_recovery_consent_projection',
    'ticket_waitlist',
];
$actualIds = array_map(static fn(array $row): string => (string)$row['id'], $data['treatments']);
sort($actualIds);
privacy_expect($actualIds === $expectedIds, 'data map must contain the scoped treatments exactly');

foreach ($data['treatments'] as $row) {
    privacy_expect(($row['basis'] ?? null) === 'review_required', $row['id'] . ' basis must stay pending legal review');
    privacy_expect(($row['consent'] ?? null) === 'review_required', $row['id'] . ' consent must stay pending legal review');
}

$rsvp = privacy_treatment($data, 'form_rsvp_association');
privacy_expect($rsvp['fields'] === ['entry_id','event_id'] && $rsvp['category'] === 'contact'
    && $rsvp['purpose'] === 'event_rsvp_entry_association_and_capacity'
    && $rsvp['providers'] === [] && $rsvp['retention'] === 'review_required',
    'RSVP association only, no duplicated payload or legal activation');
$marketing = privacy_treatment($data, 'marketing_consent');
privacy_expect($marketing['category'] === 'contact'
    && $marketing['purpose'] === 'versioned_voluntary_marketing_consent_and_revocation'
    && $marketing['fields'] === ['id','email','consent_version','origin','granted_at_utc','revoked_at_utc','unsubscribe_hash','active_slot']
    && $marketing['providers'] === [] && $marketing['retention'] === 'review_required',
    'marketing consent is distinct, hash-only and legally unapproved');
$recoveryGrant = privacy_treatment($data, 'ticket_recovery_consent_grant');
privacy_expect($recoveryGrant['fields'] === ['id','buyer_id','event_id','policy_version','origin','consented_at_utc','expires_at_utc','revoked_at_utc','active_slot']
    && $recoveryGrant['purpose'] === 'event_scoped_recovery_consent_generation_history'
    && $recoveryGrant['providers'] === []
    && $recoveryGrant['retention'] === 'review_required',
    'recovery consent remains distinct and legally unapproved');
$recoveryProjection = privacy_treatment($data, 'ticket_recovery_consent_projection');
privacy_expect($recoveryProjection['fields'] === ['buyer_id','event_id','policy_version','consented_at_utc','revoked_at_utc','expires_at_utc']
    && $recoveryProjection['purpose'] === 'legacy_event_scoped_recovery_consent_projection'
    && $recoveryProjection['providers'] === []
    && $recoveryProjection['retention'] === 'review_required',
    'recovery consent remains distinct and legally unapproved');
$controllerPhone = privacy_treatment($data, 'privacy_controller_contact');
privacy_expect($controllerPhone['category'] === 'contact' && $controllerPhone['fields'] === ['phone'], 'controller phone must be mapped to its actual contact treatment');
privacy_expect($controllerPhone['purpose'] === 'privacy_rights_contact_publication' && $controllerPhone['retention'] === 'review_required' && $controllerPhone['providers'] === [], 'public legal contact cannot inherit staff/mail delivery treatment or presume approved retention');

// Existing Sentry PHP fatal/exception telemetry: provider disclosure is
// documented, but does not grant legal approval or activate data collection.
$sentry = privacy_treatment($data, 'sentry_php_error_telemetry');
privacy_expect(
    $sentry['category'] === 'usage'
        && $sentry['purpose'] === 'php_runtime_error_monitoring'
        && $sentry['fields'] === [
            'event_id','timestamp','platform','level','environment','release',
            'php_version','sapi','release_sha','exception_type','stack_frame',
        ]
        && $sentry['providers'] === ['sentry']
        && $sentry['retention'] === 'review_required',
    'Sentry PHP telemetry must remain strictly scoped and legally unapproved'
);

$staffIdentity = privacy_treatment($data, 'staff_identity');
privacy_expect($staffIdentity['fields'] === ['staff_id','name','role','status'], 'staff identity fields drifted');
$staffContact = privacy_treatment($data, 'staff_contact');
privacy_expect($staffContact['fields'] === ['email'], 'staff contact fields drifted');
$staffAccess = privacy_treatment($data, 'staff_access_metadata');
privacy_expect($staffAccess['fields'] === ['last_access_at','failed_login_count','device_id'], 'staff access metadata fields drifted');

// T03/T04 only register future buyer/order and staff device metadata. Keep the
// legal basis and retention explicitly undecided; never declare real payments.
$buyerAccount = privacy_treatment($data, 'ticket_buyer_account');
privacy_expect(
    $buyerAccount['category'] === 'contact'
        && $buyerAccount['purpose'] === 'ticket_buyer_account'
        && $buyerAccount['fields'] === [
            'public_id','email','full_name','email_verified_at','consent_version',
            'consent_recorded_at','status','created_at','updated_at',
        ]
        && $buyerAccount['providers'] === []
        && $buyerAccount['retention'] === 'review_required',
    'buyer account map must describe only the planned identity fields without assuming a provider'
);
$buyerAuth = privacy_treatment($data, 'ticket_buyer_authentication');
privacy_expect(
    $buyerAuth['category'] === 'authentication'
        && $buyerAuth['fields'] === [
            'password_hash','security_epoch','token_hash','purpose',
            'expires_at_utc','consumed_at_utc','revoked_at_utc','session_hash','issued_epoch',
        ]
        && $buyerAuth['providers'] === []
        && $buyerAuth['retention'] === 'review_required',
    'buyer auth map must document hash-only credentials and pending retention'
);
$noticeAuthorization = privacy_treatment($data, 'ticket_event_notice_authorization');
privacy_expect($noticeAuthorization['category']==='contact' && $noticeAuthorization['fields']===[
        'notice_id','event_id','cause','decision_declared_at_utc','revision','created_by_admin_id',
        'created_at_utc','template_scope','template_key','template_id','template_version_id','template_first_published_at_utc',
        'audience_hmac','audience_hmac_version','audience_count','policy_version','confirmed','confirmed_by_admin_id',
        'confirmed_at_utc','cancelled_by_admin_id','cancelled_at_utc','buyer_id','witness_order_id','recipient_hmac',
        'intent_state','outbox_id',
    ] && $noticeAuthorization['purpose']==='event_incident_notice_revision_and_recipient_authorization'
    && $noticeAuthorization['providers']===[] && $noticeAuthorization['retention']==='review_required',
    'notice authorization is hash-only, scoped to a revision and not legally activated');
$ticketMail = privacy_treatment($data, 'ticket_mail_delivery');
privacy_expect(
    $ticketMail['category'] === 'contact'
        && $ticketMail['fields'] === [
            'message_key','payload_hash','related_ref','recipient_email','subject',
            'body_text','state','attempts','first_attempt_at','next_attempt_at',
            'locked_until','provider_message_id','last_error_code','accepted_at',
            'created_at','updated_at',
        ]
        && $ticketMail['purpose'] === 'ticket_transactional_email_delivery'
        && $ticketMail['providers'] === ['resend']
        && $ticketMail['retention'] === 'review_required',
    'outbox must register persisted PII and unapproved Resend processing'
);
$waitlist = privacy_treatment($data, 'ticket_waitlist');
privacy_expect(
    $waitlist['category'] === 'contact'
        && $waitlist['purpose'] === 'verified_opt_in_event_ticket_waitlist_and_expiring_offers'
        && $waitlist['fields'] === [
            'buyer_id','event_id','ticket_type_id','consent_version',
            'consent_at_utc','status','unsubscribe_hash','offer_hash',
            'offer_expires_at_utc','created_at_utc','updated_at_utc',
        ]
        && $waitlist['providers'] === ['resend']
        && $waitlist['retention'] === 'review_required',
    'T28 waitlist must document exact hashed-token fields and pending Resend/legal review'
);
$waitlistSql = privacy_text('database/migration_ticketing_waitlist_01.sql');
privacy_expect(
    str_contains($waitlistSql, 'CREATE TABLE IF NOT EXISTS ticket_waitlist_entries')
        && str_contains($waitlistSql, 'unsubscribe_hash CHAR(64)')
        && str_contains($waitlistSql, 'offer_hash CHAR(64)'),
    'T28 schema must persist only hashed consent/unsubscribe/offer tokens'
);
$orderPayment = privacy_treatment($data, 'ticket_order_payment');
privacy_expect(
    $orderPayment['category'] === 'financial'
        && $orderPayment['purpose'] === 'ticket_order_payment_reconciliation'
        && $orderPayment['fields'] === [
            'buyer_id','event_id','public_id','checkout_key_hash','status','total_cop',
            'ticket_type_id','ticket_name_snapshot','quantity','unit_price_cop','subtotal_cop',
            'provider','provider_reference','provider_transaction_id','gross_amount_cop',
            'fee_amount_cop','fee_vat_cop','withheld_amount_cop','net_amount_cop',
            'created_at_utc','updated_at_utc','payment_reference','note_text',
        ]
        && $orderPayment['providers'] === []
        && $orderPayment['retention'] === 'review_required',
    'payment map must list reconciliation metadata without PAN, CVV or presumed gateway access'
);


$identity = privacy_treatment($data, 'admin_identity');
privacy_expect($identity['fields'] === ['email','name','is_active','last_login_at','created_at','updated_at'], 'admin identity fields drifted');
$password = privacy_treatment($data, 'admin_password');
privacy_expect($password['category'] === 'authentication' && $password['fields'] === ['password_hash'], 'password treatment must describe only the hash field');
$totp = privacy_treatment($data, 'admin_totp');
privacy_expect($totp['fields'] === ['totp_enabled','totp_secret_enc','totp_confirmed_at'], 'TOTP treatment must describe encrypted-secret metadata');
$recovery = privacy_treatment($data, 'admin_recovery_codes');
privacy_expect($recovery['fields'] === ['admin_id','code_hash','used_at','created_at'], 'recovery treatment must describe hashed codes only');
$pendingTotp = privacy_treatment($data, 'admin_totp_pending');
privacy_expect($pendingTotp['retention'] === 'session_30d', 'pending TOTP storage retention must follow the admin session');
$session = privacy_treatment($data, 'admin_session');
privacy_expect(in_array('credential_epoch', $session['fields'], true), 'admin session map must include credential epoch');
$passwordReset = privacy_treatment($data, 'admin_password_reset');
privacy_expect($passwordReset['fields'] === ['admin_id','token_hash','expires_at','consumed_at','revoked_at','created_at'], 'password reset registry must document hash-only token state');
$recoveryDelivery = privacy_treatment($data, 'admin_recovery_delivery');
privacy_expect($recoveryDelivery['providers'] === ['smtp_mail_provider'], 'recovery delivery must expose SMTP processing');
privacy_expect($recoveryDelivery['retention'] === 'external_mailbox_review_required', 'recovery delivery retention must remain pending provider review');

$auth = privacy_text('config/admin_auth.php');
$totpSource = privacy_text('config/totp_auth.php');
$schema = privacy_text('database/schema.sql');
$totpMigration = privacy_text('database/migration_totp_foundation.sql');
privacy_expect(str_contains($auth, 'BRVTAL_ADMIN_ABSOLUTE_TIMEOUT = 2592000'), '30-day absolute admin session timeout must remain observable');
privacy_expect(str_contains($totpSource, "time() - 600"), 'pending TOTP challenge must remain 10 minutes');
privacy_expect(str_contains($totpMigration, 'totp_secret_enc TEXT'), 'TOTP secret must remain encrypted-at-rest field');
privacy_expect(str_contains($totpMigration, 'code_hash VARCHAR(255)'), 'recovery codes must remain hashed');

$contact = privacy_treatment($data, 'contact_delivery');
privacy_expect($contact['fields'] === ['name','email','subject','message'], 'contact delivery fields drifted');
privacy_expect($contact['providers'] === [], 'mail/MTA provider must remain unknown');
privacy_expect($contact['retention'] === 'external_mailbox_review_required', 'external mailbox retention must remain pending review');
$contactApi = privacy_text('api/contact.php');
$contactConfig = privacy_text('config/public_contact.php');
$capture = privacy_treatment($data, 'contact_capture');
privacy_expect($capture['fields'] === ['name','email','subject','message','entry_id','form_key','version_number','definition_sha256','idempotency_digest','created_at_utc','purpose_key','notice_version','retention_policy_key','retention_until_utc','state','redacted_at_utc','action_key'], 'contact capture fields drifted');
privacy_expect($capture['basis'] === 'review_required' && $capture['retention'] === 'contact_capture_24m' && $capture['consent'] === 'review_required' && $capture['providers'] === [], 'capture keeps basis/consent pending; retention is the owner-approved 24 months (#2321)');
require_once __DIR__ . '/../config/form_entries.php';
privacy_expect(brvtal_contact_capture_policy([]) === null, 'capture is off by default');
try {
    brvtal_contact_capture_policy(['contact'=>['capture'=>['enabled'=>true]]]);
    privacy_expect(false, 'capture without approved policy must fail closed');
} catch (RuntimeException $e) {
    privacy_expect($e->getMessage() === 'CONTACT_CAPTURE_UNAVAILABLE', 'capture policy rejection');
}
privacy_expect(str_contains($contactApi, 'brvtal_contact_capture_policy($config) !== null') && str_contains($contactApi, 'brvtal_contact_capture(db()'), 'database capture requires explicit policy gate');
privacy_expect(str_contains($contactConfig, 'return @mail('), 'contact flow must still use host mail transport without inventing a provider');

$management = privacy_treatment($data, 'form_entry_management');
privacy_expect($management['fields'] === ['entry_id', 'revision', 'workflow_state', 'action_kind', 'actor_admin_id', 'created_at_utc', 'note_text'], 'form management metadata and internal notes must be documented');
privacy_expect($management['category'] === 'contact' && $management['purpose'] === 'form_entry_management'
    && $management['basis'] === 'review_required' && $management['retention'] === 'review_required'
    && $management['consent'] === 'review_required' && $management['providers'] === [], 'form management remains legally unapproved');

$contactRate = privacy_treatment($data, 'contact_rate_limit');
privacy_expect($contactRate['fields'] === ['client_key_hash','timestamps'], 'contact rate limit must document hash and timestamps only');
privacy_expect($contactRate['retention'] === 'review_required', 'contact rate-limit storage retention must remain pending review');
privacy_expect(!in_array('ip', $contactRate['fields'], true), 'raw contact IP must not be declared as persisted');
privacy_expect(str_contains($contactConfig, "hash('sha256', brvtal_contact_resolve_client_ip"), 'contact rate-limit key must derive from an IP hash');
privacy_expect(str_contains($contactConfig, 'int $windowSeconds = 900'), 'contact rate-limit window must remain 15 minutes');

$passwordRate = privacy_text('config/password_rate_limit.php');
$totpRate = privacy_text('config/totp_rate_limit.php');
foreach (['auth_password_rate_limit','auth_totp_rate_limit'] as $id) {
    $row = privacy_treatment($data, $id);
    privacy_expect($row['fields'] === ['client_key_hash','attempts','blocked_until'], $id . ' must not declare raw IP/email persistence');
    privacy_expect($row['retention'] === 'review_required', $id . ' storage retention must remain pending review');
}
privacy_expect(str_contains($passwordRate, 'BRVTAL_PASSWORD_RATE_LIMIT_WINDOW = 900'), 'password rate-limit window must remain 15 minutes');
privacy_expect(str_contains($passwordRate, "hash('sha256'") && str_contains($passwordRate, 'strtolower(trim($email))'), 'password rate-limit filename must remain derived hash');
privacy_expect(str_contains($totpRate, 'BRVTAL_TOTP_RATE_LIMIT_WINDOW = 900'), 'TOTP rate-limit window must remain 15 minutes');
privacy_expect(str_contains($totpRate, "hash('sha256'") && str_contains($totpRate, '$adminId'), 'TOTP rate-limit filename must remain derived hash');

$internal = privacy_treatment($data, 'internal_analytics_events');
privacy_expect($internal['fields'] === ['event_name','page_url','referrer','locale','user_agent','created_at'], 'internal analytics map must match schema');
privacy_expect(str_contains($schema, 'CREATE TABLE analytics_events'), 'internal analytics table must remain observable in schema');

foreach ($data['treatments'] as $row) {
    if (($row['id'] ?? null) === 'public_gtm_measurement') {
        continue;
    }
    privacy_expect(
        !in_array('google_analytics', $row['providers'] ?? [], true),
        ($row['id'] ?? 'unknown') . ' must not declare Google Analytics'
    );
}
$gtm = privacy_treatment($data, 'public_gtm_measurement');
privacy_expect($gtm['providers'] === ['google_analytics'], 'public GTM is the only treatment allowed to declare Google Analytics');
privacy_expect($gtm['retention'] === 'review_required', 'external GTM/GA retention must remain unknown');
$gtmBootstrap = privacy_text('js/public-analytics.js');
privacy_expect(str_contains($gtmBootstrap, 'https://www.googletagmanager.com/gtm.js?id='), 'public analytics must use observable GTM layer');
privacy_expect(str_contains($gtmBootstrap, "analytics_storage: 'granted'"), 'current analytics consent default must stay explicitly documented by code');

$expectedDocs = [
    'politica-tratamiento.md',
    'aviso-privacidad.md',
    'terminos-condiciones.md',
    'registro-tratamientos.md',
    'canal-derechos.md',
    'retencion.md',
];
$privacyDir = __DIR__ . '/../docs/privacidad';
$actualDocs = array_map(basename(...), glob($privacyDir . '/*.md') ?: []);
sort($actualDocs);
$expectedNames = $expectedDocs;
sort($expectedNames);
privacy_expect($actualDocs === $expectedNames, 'privacy directory must contain exactly the six Factory documents');

$policy = privacy_text('docs/privacidad/politica-tratamiento.md');
$notice = privacy_text('docs/privacidad/aviso-privacidad.md');
$register = privacy_text('docs/privacidad/registro-tratamientos.md');
$retention = privacy_text('docs/privacidad/retencion.md');
foreach ($data['treatments'] as $row) {
    $providers = $row['providers'] === [] ? 'ninguno_declarado' : implode(', ', $row['providers']);
    $tableRow = '| ' . implode(' | ', [
        $row['id'],
        $row['category'],
        implode(', ', $row['fields']),
        $row['purpose'],
        $row['basis'],
        $row['consent'],
        $providers,
        $row['retention'],
    ]) . ' |';
    privacy_expect(str_contains($policy, $tableRow), $row['id'] . ' must be derived into policy');
    privacy_expect(str_contains($notice, $tableRow), $row['id'] . ' must be derived into privacy notice');

    $quotedFields = implode(', ', array_map(
        static fn(string $field): string => '`' . $field . '`',
        $row['fields']
    ));
    $quotedProviders = $row['providers'] === []
        ? 'ninguno_declarado'
        : implode(', ', array_map(
            static fn(string $provider): string => '`' . $provider . '`',
            $row['providers']
        ));
    privacy_expect(
        str_contains($register, '## ' . $row['id'])
            && str_contains($register, '- Campos de software: ' . $quotedFields)
            && str_contains($register, '- Proveedores: ' . $quotedProviders),
        $row['id'] . ' must be derived into treatment register'
    );

    $retentionRow = '| ' . $row['id'] . ' | ' . $row['category'] . ' | '
        . $row['retention'] . ' | review_required |';
    privacy_expect(
        str_contains($retention, $retentionRow),
        $row['id'] . ' must be derived into retention table'
    );
}

$privacyWorkflow = privacy_text('.github/workflows/privacidad.yml');
$auditWorkflow = privacy_text('.github/workflows/auditoria-privacidad.yml');
foreach ([$privacyWorkflow,$auditWorkflow] as $workflow) {
    privacy_expect(substr_count($workflow, BRVTAL_PRIVACY_FACTORY_SHA) === 2, 'caller and kit_ref must pin the same immutable Factory SHA');
    privacy_expect(!str_contains($workflow, 'secrets:'), 'privacy workflows must not inherit or declare secrets');
}
privacy_expect(str_contains($privacyWorkflow, "permissions:\n  contents: read"), 'PR privacy caller must be read-only');
privacy_expect(str_contains($auditWorkflow, "permissions:\n  contents: read\n  issues: write"), 'audit caller must have only contents read + issues write');
privacy_expect(str_contains($auditWorkflow, 'label_language: en'), 'BRVTAL privacy auditor must create English labels');

$allArtifacts = privacy_text('datos.yml');
foreach ($expectedDocs as $name) $allArtifacts .= "\n" . privacy_text('docs/privacidad/' . $name);
privacy_expect(!preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $allArtifacts), 'privacy artifacts must not embed a real email address');
privacy_expect(str_contains($allArtifacts, BRVTAL_PRIVACY_PLACEHOLDER), 'legal/controller placeholders must remain visible');
privacy_expect(str_contains(privacy_text('docs/privacidad/politica-tratamiento.md'), 'no constituye aprobación jurídica'), 'policy must not claim legal approval');

echo "BRVTAL privacy-as-code contract tests passed.\n";
