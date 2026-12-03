<?php
declare(strict_types=1);

require_once __DIR__ . '/home-partials-composition.php';

$root = dirname(__DIR__);
$readme = (string) file_get_contents($root . '/README.md');
$readmeContractWorkflow = (string) file_get_contents($root . '/.github/workflows/readme-contract.yml');
$workflow = (string) file_get_contents($root . '/.github/workflows/update-release-metadata.yml');
$coordinationWorkflow = (string) file_get_contents($root . '/.github/workflows/work-coordination.yml');
$factoryCoordinationAdoption = (string) file_get_contents($root . '/tests/test_factory_coordination_adoption.py');
$performanceWorkflow = (string) file_get_contents($root . '/.github/workflows/production-performance.yml');
$performancePrerequisite = (string) file_get_contents($root . '/scripts/production-performance-prerequisite.py');
$performanceProbe = (string) file_get_contents($root . '/tests/e2e/production-performance-probe.mjs');
$agents = (string) file_get_contents($root . '/AGENTS.md');
$publicHtaccess = (string) file_get_contents($root . '/.htaccess');
$privateHtaccess = (string) file_get_contents($root . '/.private/.htaccess');
$indexPhp = (string) file_get_contents($root . '/index.php');
$indexHtml = brvtal_test_composed_home();

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Project operations contract failed: {$message}\n");
        exit(1);
    }
};

// README Contract v2 is a linked operational cover, not a per-PR deploy snapshot.
$assert(str_starts_with($readme, '# BRVTAL'), 'README must preserve BRVTAL identity');
foreach ([
    '## Operational Cockpit',
    '## Work Queue',
    '## Qué hace el producto',
    '## Arquitectura en 60 segundos',
    '## Stack e infraestructura',
    '## Ciclo de entrega',
    '## Calidad y seguridad',
    '## Roadmap y fuentes de verdad',
    '## Desarrollo local',
    '## Mapa de la fábrica',
] as $heading) {
    $assert(str_contains($readme, $heading), "README Contract v2 must contain {$heading}");
}
$assert(str_contains($readme, 'README Contract v2'), 'README must identify its current contract');
$assert(!str_contains($readme, 'factory:status') && !str_contains($readme, 'factory:progress-readiness'), 'README v2 must omit legacy derived markers');
$assert(!str_contains($readme, 'Progress + Readiness') && !str_contains($readme, 'UNKNOWN'), 'README v2 must omit legacy readiness and placeholder tables');
$assert(str_contains($readme, 'https://github.com/pl0n3r/brvtal/actions'), 'README v2 must link real GitHub Actions');
$assert(str_contains($readme, 'https://github.com/pl0n3r/brvtal/releases'), 'README v2 must link real GitHub Releases');
$assert(str_contains($readme, 'https://control.condorapp.com.co/'), 'README v2 must link the canonical ControlBot Orchestrator');
$assert(str_contains($readme, '**NOW:**') && str_contains($readme, '**NEXT:**') && str_contains($readme, '**LATER:**') && str_contains($readme, '**BLOCKED:**'), 'README must expose the four canonical Work Queue lanes');
$assert(str_contains($readme, 'https://github.com/pl0n3r/brvtal/issues/533'), 'README Work Queue must link the canonical roadmap');
$assert(!str_contains($readme, '<!-- brvtal:git-delta -->'), 'README must not retain the retired per-PR Git delta block');
$assert(!str_contains($readme, '<!-- brvtal:gate-plan -->'), 'README must not retain the retired per-PR gate-plan block');
$assert(!str_contains($readme, '## 3. Arquitectura general'), 'README must not regress to the old cumulative architecture manual');
$assert(!str_contains($readme, 'Checklist de características solicitadas vs estado actual'), 'README must not accumulate the historical feature checklist');

// Compact single-source agent operating contract.
$assert(str_contains($agents, 'CANONICAL BOOTSTRAP FOR CHATGPT, CODEX OR ANY CODING AGENT'), 'AGENTS must identify itself as the canonical coding-agent bootstrap');
$assert(str_contains($agents, 'no previous chat, saved memory, prompt history or human recap is required'), 'AGENTS must explicitly avoid chat-memory dependency');
$assert(str_contains($agents, '## 0. Source ownership'), 'AGENTS must define source ownership before execution rules');
$assert(str_contains($agents, '## 1. Start / resume protocol'), 'AGENTS must contain a deterministic startup protocol');
$assert(str_contains($agents, '## 2. Autonomy and maximum work per turn'), 'AGENTS must encode autonomous maximum-work-per-turn behavior');
$assert(str_contains($agents, 'A progress update is not itself a reason to return control.'), 'AGENTS must not stop on micro-progress');
$assert(str_contains($agents, 'Is there still a useful, safe, authorized and compatible action I can execute now?'), 'AGENTS must require a final useful-work check before returning control');
$assert(str_contains($agents, '## 3. Parallel execution'), 'AGENTS must keep safe parallelization as a first-class operating rule');
$assert(str_contains($agents, 'Keep exactly **one active implementation work line per repository**'), 'AGENTS must enforce the Factory single-implementation-agent rule');
$assert(str_contains($agents, 'Parallelize independent read-only inspection'), 'AGENTS must preserve safe read-only parallelism');
$assert(str_contains($agents, '**Merges to `main` are always serialized.**'), 'AGENTS must keep main merges serialized');
$assert(str_contains($agents, '## 6. Compact BRVTAL invariants'), 'AGENTS must retain only compact execution-critical product invariants');
$assert(str_contains($agents, 'ONE SHELL / ONE SIDEBAR / ONE SESSION / ONE CENTRAL WORKSPACE'), 'AGENTS must preserve canonical DISCADMIN architecture');
$assert(str_contains($agents, '## 8. Tests, CI and review gates'), 'AGENTS must document canonical validation mechanics');
$assert(str_contains($agents, '## 9. Release and delivery loop'), 'AGENTS must preserve the autonomous delivery loop');
$assert(str_contains($agents, 'README Contract v2'), 'AGENTS must describe README Contract v2 as the current README authority');
$assert(str_contains($agents, '## 10. Roadmap and progress ownership'), 'AGENTS must expose the canonical execution-roadmap handoff');
$assert(str_contains($agents, 'GitHub Issue **#533** is the canonical execution roadmap'), 'AGENTS must identify Issue #533 as the single execution-order source');
$assert(str_contains($agents, '✅ ~~Struck through~~') && str_contains($agents, '🚧 Normal text'), 'AGENTS must preserve canonical completed vs pending progress markers');
$assert(str_contains($agents, '## 12. Maintenance contract'), 'AGENTS must require future sessions to maintain durable operating state');
$assert(str_contains($agents, 'Read AGENTS.md and continue the project autonomously'), 'AGENTS must define a minimal future-session prompt');
$assert(str_contains($agents, '`README.md` follows the same changed-file collision rules as any other path'), 'AGENTS must apply ordinary collision rules to README');
$assert(str_contains($agents, 'docs/BRVTAL-SPEC.md') && str_contains($agents, 'product, architecture and functional rules'), 'AGENTS must delegate product semantics to BRVTAL-SPEC');
$assert(!str_contains($agents, '## 3. Current implemented product state'), 'AGENTS must not regress to an implemented-product inventory');
$assert(!str_contains($agents, '## 4. Recent product decisions that must not be lost'), 'AGENTS must not regress to a numbered product-decision ledger');
$assert(!str_contains($agents, 'After v0.1.22 is merged'), 'AGENTS must not retain the obsolete v0.1.22 coordination bootstrap condition');
$assert(!str_contains($agents, 'PR #571 is the one-time bootstrap'), 'AGENTS must not retain historical reservation bypasses');
$assert(!str_contains($agents, '## 9. Current priorities'), 'AGENTS must not duplicate roadmap priorities outside Issue #533');
// The approved Factory #1082 block is generated, not local operating prose.
// Keep the original total-byte budget and apply the original line budget to
// every byte outside the exact, authenticated managed block.
$agentsBudgetError = static function (string $document): ?string {
    if (strlen($document) >= 30000) {
        return 'total_bytes';
    }
    if (preg_match('//u', $document) !== 1
        || preg_match('/[\x00\x0B\x0C\x0D\x1C-\x1E\x{0085}\x{2028}\x{2029}]/u', $document) !== 0) {
        return 'invalid_document';
    }

    $begin = '<!-- factory-principios-sync:start -->';
    $end = '<!-- factory-principios-sync:end -->';
    $lines = explode("\n", $document);
    $start = null;
    $finish = null;
    $fence = null;
    $commentOpen = false;
    foreach ($lines as $index => $line) {
        if (stripos($line, 'factory-principios-sync') !== false) {
            if ($fence !== null || $commentOpen) {
                return 'invalid_markers';
            }
            if ($line === $begin && $start === null && $finish === null) {
                $start = $index;
            } elseif ($line === $end && $start !== null && $finish === null) {
                $finish = $index;
            } else {
                return 'invalid_markers';
            }
            continue;
        }
        // Match the published planner's fence semantics; a literal example
        // is not a generated block, even when its marker lines look valid.
        if ($fence !== null) {
            if (preg_match('/^ {0,3}(' . $fence[0] . '{' . strlen($fence) . ',})[ \t]*$/D', $line) === 1) {
                $fence = null;
            }
            continue;
        }
        if (!$commentOpen && preg_match('/^ {0,3}(' . '\x60{3,}|~{3,})/', $line, $match) === 1) {
            $fence = $match[1];
            continue;
        }
        preg_match_all('/<!--|-->/', $line, $commentTokens);
        foreach ($commentTokens[0] as $token) {
            $commentOpen = $token === '<!--';
        }
    }
    if ($start === null || $finish === null || $fence !== null || $commentOpen) {
        return 'invalid_markers';
    }

    $body = implode("\n", array_slice($lines, $start + 1, $finish - $start - 1));
    // Same exact UTF-8 body (without delimiter lines or trailing LF) as
    // Factory's published plan_sync_agentes_consumidores.py.
    if (hash('sha256', $body) !== '38febb092ddc0cc86d4e89dcf37f20399488f0cee1498df795b07d7c5af2be3f') {
        return 'invalid_digest';
    }
    $local = $start === 0 ? '' : implode("\n", array_slice($lines, 0, $start)) . "\n";
    $local .= implode("\n", array_slice($lines, $finish + 1));
    if (str_contains($local, '## Principios de construcción de la fábrica')) {
        return 'invalid_markers';
    }
    return substr_count($local, "\n") + 1 <= 360 ? null : 'local_lines';
};

$agentsBudgetResult = $agentsBudgetError($agents);
$assert($agentsBudgetResult === null, 'AGENTS managed-block and local budget contract: ' . ($agentsBudgetResult ?? 'ok'));

// Derive fixtures only from the real block after its pinned digest is verified.
$beginMarker = '<!-- factory-principios-sync:start -->';
$endMarker = '<!-- factory-principios-sync:end -->';
$managedStart = strpos($agents, $beginMarker);
$managedEnd = strpos($agents, $endMarker);
$managed = substr($agents, $managedStart, $managedEnd + strlen($endMarker) - $managedStart) . "\n";
$local359 = str_repeat("local\n", 359);
$assert($agentsBudgetError($local359 . $managed) === null, 'AGENTS must allow exactly 360 local lines');
$assert($agentsBudgetError($managed . $local359) === null, 'AGENTS must count local suffix lines');
$assert($agentsBudgetError($local359 . rtrim($managed, "\n")) === null, 'AGENTS must handle a standalone end marker at EOF');
$assert($agentsBudgetError(str_repeat('x', 29999 - strlen($managed) - 1) . "\n" . $managed) === null, 'AGENTS must allow 29999 total bytes');
foreach ([
    'local prefix overflow' => [$local359 . "extra\n" . $managed, 'local_lines'],
    'local suffix overflow' => [$managed . $local359 . "extra\n", 'local_lines'],
    'combined local overflow' => [str_repeat("local\n", 180) . $managed . str_repeat("local\n", 180), 'local_lines'],
    'total byte overflow' => [str_repeat('x', 30000 - strlen($managed) - 1) . "\n" . $managed, 'total_bytes'],
    'changed digest' => [str_replace($beginMarker, $beginMarker . "\nextra", $managed), 'invalid_digest'],
    'duplicate block' => [$managed . $managed, 'invalid_markers'],
    'missing end' => [str_replace($endMarker, '', $managed), 'invalid_markers'],
    'missing start' => [str_replace($beginMarker, '', $managed), 'invalid_markers'],
    'reversed delimiters' => [$endMarker . "\n" . $managed, 'invalid_markers'],
    'non-standalone marker' => [str_replace($beginMarker, ' ' . $beginMarker, $managed), 'invalid_markers'],
    'truncated marker' => [$managed . "<!-- factory-principios-sync:start\n", 'invalid_markers'],
    'no managed block' => ["local\n", 'invalid_markers'],
    'literal fence' => ["\x60\x60\x60markdown\n" . $managed . "\x60\x60\x60\n", 'invalid_markers'],
    'literal tilde fence' => ["~~~markdown\n" . $managed . "~~~\n", 'invalid_markers'],
    'nested comment' => ["<!--\n" . $managed . "-->\n", 'invalid_markers'],
    'ambiguous heading' => [$managed . "## Principios de construcción de la fábrica\n", 'invalid_markers'],
    'alternate line separator' => [$managed . "local\x0Bextra", 'invalid_document'],
] as $fixture => [$document, $expectedError]) {
    $assert($agentsBudgetError($document) === $expectedError, "AGENTS budget fixture must reject {$fixture}");
}

// Multi-agent work-coordination contract.
$assert(str_contains($agents, '## 4. Multi-agent work coordination'), 'AGENTS must document canonical multi-agent coordination');
$assert(str_contains($agents, 'work/issue-N') && str_contains($agents, '/take'), 'AGENTS must document reservation branch and command');
$assert(str_contains($coordinationWorkflow, 'name: Work Coordination'), 'work-coordination workflow must exist');
$assert(str_contains($coordinationWorkflow, 'issue_comment:') && str_contains($coordinationWorkflow, 'pull_request:'), 'work-coordination workflow must synchronize commands and PR state');
$assert(str_contains($coordinationWorkflow, 'pl0n3r/factory/.github/workflows/coordinacion.yml@v1'), 'coordination events must use the published Factory v1 authority');
$assert(str_contains($coordinationWorkflow, 'profile: en'), 'BRVTAL coordination must use the Factory English profile');
$assert(str_contains($coordinationWorkflow, 'operation: sweep'), 'Factory coordination must preserve stale-reservation sweep');
$assert(!is_file($root . '/scripts/work_coordinator.py'), 'repository-local coordinator must be removed after Factory parity');
$assert(!is_file($root . '/tests/test_work_coordinator.py'), 'legacy coordinator tests must be removed with local authority');
$assert(str_contains($factoryCoordinationAdoption, 'test_recovery_and_validation_semantics_are_preserved'), 'adoption tests must retain recovery and validation contract coverage');
$assert(str_contains($workflow, 'Checkout published Factory v1 behavior harness'), 'BRVTAL CI must execute the published Factory v1 behavior harness');
foreach ([
    'test_reserve_work_creates_atomic_lock_and_session',
    'test_stale_reservation_reuses_existing_branch_and_pr',
    'test_validate_pull_checks_active_session',
    'test_validate_pull_rejects_open_pr_overlap',
    'test_english_profile_supports_brvtal_coordination_contract',
    'test_english_profile_reads_brvtal_legacy_reservations',
    'test_profiles_fail_closed_on_authority_and_collision_errors',
] as $factoryParityTest) {
    $assert(str_contains($workflow, $factoryParityTest), "Factory parity harness must execute {$factoryParityTest}");
}
$assert(str_contains($workflow, "  coordination:\n"), 'BRVTAL CI must expose the local adoption-contract gate');
$assert(str_contains($workflow, "  coordination-pr:\n"), 'BRVTAL CI must expose Factory reusable PR validation');
$assert(str_contains($workflow, 'COORDINATION_RESULT: ${{ needs.coordination.result }}'), 'validation summary must publish the coordination contract result');
$assert(str_contains($workflow, 'COORDINATION_PR_RESULT: ${{ needs.coordination-pr.result }}'), 'validation summary must publish Factory PR validation');
$assert(str_contains($coordinationWorkflow, 'group: brvtal-work-coordination'), 'coordination workflow must serialize mutation events repository-wide');
$assert(str_contains($coordinationWorkflow, 'cancel-in-progress: false'), 'coordination workflow must queue instead of cancelling the active mutation');
$assert(str_contains($coordinationWorkflow, 'queue: max'), 'coordination workflow must preserve all pending mutation events');
$assert(!str_contains($coordinationWorkflow, "format('work/issue-{0}', github.event.issue.number)"), 'coordination workflow concurrency must not vary by Issue');
$assert(!str_contains($coordinationWorkflow, 'github.event.pull_request.head.ref'), 'coordination workflow concurrency must not vary by PR branch');
$assert(str_contains($workflow, 'needs: [preflight, coordination, coordination-pr, fast, database, browser, realstack, webkit, recovery]'), 'validate must aggregate Factory coordination with every canonical gate');

// CI/deployment observability, consolidated fast gate and metadata safety contract.
$assert(str_contains($workflow, 'GITHUB_STEP_SUMMARY'), 'BRVTAL CI must publish GitHub Actions job summaries');
$assert(str_contains($workflow, 'Deploy eligibility'), 'CI summary must state whether a run is deploy-eligible');
$assert(str_contains($workflow, 'Changed files'), 'CI summary must expose changed-file context');
$assert(str_contains($workflow, "  preflight:\n"), 'CI must expose one short always-on preflight planner');
$assert(str_contains($workflow, "  fast:\n"), 'CI must expose the fast syntax/contract gate after preflight');
$assert(!str_contains($workflow, "  plan:\n"), 'CI must not reintroduce a second planning runner');
$assert(str_contains($workflow, 'Run PHP 8.5 compatibility and contract suite'), 'fast must absorb the production PHP compatibility suite');
$assert(!str_contains($workflow, 'readme-dashboard.py'), 'main CI must not retain the retired per-PR README dashboard validator');
$assert(!is_file($root . '/scripts/readme-dashboard.py'), 'legacy README dashboard validator must stay retired');
$assert(str_contains($readmeContractWorkflow, 'uses: pl0n3r/factory/.github/workflows/readme.yml@v1'), 'README validation must delegate to published Factory v1');
$assert(str_contains($workflow, "  database:\n") && str_contains($workflow, "  browser:\n"), 'CI must split database and Chromium validation into independent path-aware jobs');
$assert(str_contains($workflow, "  realstack:\n") && str_contains($workflow, "  webkit:\n"), 'CI must keep real-stack and targeted WebKit validation independent');
$assert(str_contains($workflow, "  recovery:\n"), 'CI must keep isolated backup recovery as a path-aware job');
$assert(str_contains($workflow, "  validate:\n"), 'CI must preserve a final validate check for branch-protection compatibility');
$assert(str_contains($workflow, 'needs: [preflight, coordination, coordination-pr, fast, database, browser, realstack, webkit, recovery]'), 'final validate must aggregate every validation layer');
$assert(str_contains($workflow, 'run_recovery'), 'CI must make recovery path-aware');
$assert(str_contains($workflow, 'Pull requests and exact') && str_contains($workflow, 'pushes use the same diff-aware gates'), 'exact main must use the same diff-aware scope instead of forcing every expensive job');
$assert(str_contains($workflow, 'actions/cache@55cc8345863c7cc4c66a329aec7e433d2d1c52a9 # v6.1.0'), 'browser/npm setup must use pinned reusable Actions caches');
$assert(str_contains($workflow, '--project=chromium'), 'normal browser gate must target Chromium explicitly');
$assert(str_contains($workflow, '--project=webkit-totp'), 'WebKit must remain a targeted TOTP regression');
$assert(str_contains($workflow, 'run_webkit'), 'CI must make WebKit path-aware');
$assert(!str_contains($workflow, 'mariadb-client'), 'CI must not replace the runner MySQL client with mariadb-client');
$assert(!preg_match('/git\s+(?:add|commit)[^\n]*config\/version\.php/i', $workflow), 'CI must not commit config/version.php');
$assert(!preg_match('/(?:>|>>|tee\s+)[^\n]*config\/version\.php/i', $workflow), 'CI must not rewrite config/version.php');
$assert(str_contains($workflow, 'deploy_bound: ${{ steps.scope.outputs.deploy_bound }}'), 'preflight must publish product/runtime deploy-bound classification');
$assert(str_contains($workflow, 'BRVTAL_DEPLOY_BOUND: ${{ steps.scope.outputs.deploy_bound }}'), 'version validation must consume product/runtime deploy-bound classification');
$assert(str_contains($workflow, 'Repository-only maintenance: product version may remain unchanged.'), 'non-runtime maintenance must not require artificial product-version bumps');
$assert(!is_file($root . '/.github/workflows/php85-compatibility.yml'), 'standalone PHP compatibility workflow must stay retired');
$assert(!is_file($root . '/.github/workflows/readme-deploy-snapshot.yml'), 'standalone README snapshot workflow must stay retired');
$assert(!is_file($root . '/.github/workflows/backup-recovery-rehearsal.yml'), 'standalone recovery workflow must stay retired');
$assert(!is_file($root . '/.github/workflows/production-smoke-contract.yml'), 'standalone production-smoke contract workflow must stay retired');

// Automatic production performance requires both exact-main CI and the canonical deploy observer for the same SHA.
$assert(str_contains($performanceWorkflow, 'name: Production Performance'), 'production performance workflow must remain explicit');
$assert(str_contains($performanceWorkflow, 'workflow_dispatch:'), 'production performance measurement must be manually repeatable');
$assert(str_contains($performanceWorkflow, 'workflows: ["BRVTAL CI", "Production Deploy Observer"]'), 'production performance must coordinate exact-main CI with canonical deploy observation');
$assert(str_contains($performanceWorkflow, 'actions: read'), 'production performance coordination must have read-only Actions visibility');
$assert(str_contains($performanceWorkflow, 'production-deploy-observer.yml') && str_contains($performanceWorkflow, 'update-release-metadata.yml'), 'automatic performance must verify the same-SHA counterpart workflow');
$assert(str_contains($performanceWorkflow, 'python scripts/production-performance-prerequisite.py'), 'automatic performance must delegate prerequisite ownership to the tested helper');
$assert(str_contains($performancePrerequisite, 'source_not_later_completion'), 'performance prerequisite helper must prevent duplicate automatic measurement ownership');
$assert(str_contains($performanceWorkflow, 'group: brvtal-production-performance-${{ github.event.workflow_run.head_sha || github.sha }}'), 'performance concurrency must be source-SHA scoped');
$assert(str_contains($performanceWorkflow, 'cancel-in-progress: false'), 'coordination-only runs must not cancel the unique measurement owner');
$assert(str_contains($performanceWorkflow, 'steps.prerequisites.outputs.ready'), 'automatic performance must measure only after both prerequisites are green');
$assert(str_contains($performanceWorkflow, 'https://www.brvtal.com.co/'), 'production performance workflow must target the canonical www origin');
$assert(str_contains($performanceWorkflow, 'github.event.workflow_run.head_sha'), 'production performance workflow must preserve exact-main SHA traceability');
$assert(!str_contains($performanceWorkflow, '?v=$short_sha') && !str_contains($performanceWorkflow, 'Wait for exact Hostinger deploy'), 'production performance must not duplicate Hostinger deploy polling');
$assert(str_contains($performanceWorkflow, 'production-performance-mobile.json') && str_contains($performanceWorkflow, 'production-performance-desktop.json'), 'production performance workflow must retain mobile and desktop evidence');
$assert(
    str_contains($performanceWorkflow, 'actions/upload-artifact@cf430e030ddbb5b0abf93d22962f4752f3646cd9 # v7.0.2'),
    'production performance evidence must use the immutable upload-artifact v7.0.2 pin'
);
$assert(
    str_contains($performanceWorkflow, 'name: production-performance-${{ github.run_id }}')
        && str_contains($performanceWorkflow, 'path: |')
        && str_contains($performanceWorkflow, 'artifacts/production-performance-*.json')
        && str_contains($performanceWorkflow, 'artifacts/production-concept05-*.png')
        && str_contains($performanceWorkflow, 'artifacts/production-concept05-visual.json')
        && str_contains($performanceWorkflow, 'if-no-files-found: error')
        && str_contains($performanceWorkflow, 'retention-days: 14'),
    'production performance evidence must preserve artifact shape and fourteen-day retention'
);
$assert(str_contains($performanceProbe, 'largest-contentful-paint'), 'production performance probe must observe LCP directly in Chromium');
$assert(str_contains($performanceProbe, 'layout-shift'), 'production performance probe must observe CLS directly in Chromium');
$assert(str_contains($performanceProbe, 'resourceLoadDelay'), 'production performance probe must expose LCP resource load delay');
$assert(str_contains($performanceProbe, 'resourceLoadDuration'), 'production performance probe must expose LCP resource load duration');
$assert(str_contains($performanceProbe, 'elementRenderDelay'), 'production performance probe must expose LCP element render delay');

// Public web-server performance contract: compress text payloads and cache deploy-versioned assets without wasting CPU on binaries.
$assert(str_contains($publicHtaccess, '<IfModule mod_deflate.c>'), 'public .htaccess must enable Apache/LiteSpeed-compatible compression when available');
$assert(str_contains($publicHtaccess, 'DEFLATE text/html'), 'HTML responses must be compression-eligible');
$assert(str_contains($publicHtaccess, 'application/javascript'), 'JavaScript responses must be compression-eligible');
$assert(str_contains($publicHtaccess, 'application/x-javascript'), 'LiteSpeed application/x-javascript responses must be compression-eligible');
$assert(str_contains($publicHtaccess, 'application/json'), 'JSON responses must be compression-eligible');
$assert(str_contains($publicHtaccess, 'image/svg+xml'), 'SVG responses must be compression-eligible');
$assert(!str_contains($publicHtaccess, 'DEFLATE image/jpeg'), 'JPEG assets must not be redundantly recompressed by mod_deflate');
$assert(!str_contains($publicHtaccess, 'DEFLATE font/woff2'), 'WOFF2 assets must not be redundantly recompressed by mod_deflate');
$assert(str_contains($publicHtaccess, 'ExpiresByType application/x-javascript "access plus 1 year"'), 'LiteSpeed JavaScript MIME must receive a one-year expiry');
$assert(str_contains($publicHtaccess, 'ExpiresByType text/javascript "access plus 1 year"'), 'text/javascript responses must receive a one-year expiry');
$assert(preg_match('/FilesMatch\s+"\\\\\.\(\?:css\|js\|/i', $publicHtaccess) === 1 || str_contains($publicHtaccess, '(?:css|js|'), 'immutable static-asset cache policy must include JavaScript');
$assert(str_contains($publicHtaccess, 'max-age=31536000, immutable'), 'versioned static assets must retain immutable one-year Cache-Control');

// Web-deny contract for the project-level private storage root.
$assert(str_contains($privateHtaccess, 'Options -Indexes'), '.private must disable directory indexing');
$assert(str_contains($privateHtaccess, 'Require all denied'), '.private must use Apache 2.4/LiteSpeed deny syntax');
$assert(str_contains($privateHtaccess, 'Deny from all'), '.private must retain legacy access-compat denial');

// Public asset request dedupe: decorative copies must reuse the same deploy-versioned URLs.
require_once $root . '/config/public_assets.php';
$assetFixture = '<html><head></head><body>'
    . '<img class="hero-logo" src="assets/brvtal-logo.jpeg">'
    . '<div class="hero-logo-glitch"></div>'
    . '<img src="assets/flyers/F60DFB48-3DB5-4E3E-B627-BF1B8129EB1D_1_105_c.jpeg">'
    . '<div class="genesis-bg"></div>'
    . '</body></html>';
$assetFixture = brvtal_public_dedupe_decorative_assets($assetFixture);
$assetFixture = brvtal_public_version_assets($assetFixture, 'abc1234');
$assert(str_contains($indexPhp, 'brvtal_public_dedupe_decorative_assets($html)'), 'Home renderer must normalize decorative asset URLs before versioning');
$assert(substr_count($assetFixture, 'assets/brvtal-logo.jpeg?v=abc1234') === 3, 'favicon, hero and glitch logo must share one versioned cache URL');
$assert(substr_count($assetFixture, 'F60DFB48-3DB5-4E3E-B627-BF1B8129EB1D_1_105_c.jpeg?v=abc1234') === 2, 'Genesis image and decorative background must share one versioned cache URL');
$assert(str_contains($assetFixture, 'rel="icon"'), 'Home must declare an explicit favicon instead of triggering /favicon.ico');
$assert(str_contains($assetFixture, 'background-image:none'), 'decorative CSS backgrounds must be suppressed before browser fetch');
$assert(str_contains($assetFixture, 'assets/brvtal-logo-640.webp?v=abc1234 640w'), 'decorative logo WebP srcset must receive deploy versioning');
$assert(str_contains($assetFixture, 'assets/flyers/genesis-640.webp?v=abc1234 640w'), 'decorative Genesis WebP srcset must receive deploy versioning');
$assert(str_contains($indexHtml, 'assets/brvtal-logo-640.webp 640w, assets/brvtal-logo-886.webp 886w'), 'Home hero must expose responsive desktop WebP derivatives');
$assert(
    str_contains($indexHtml, 'data-c5-board="02-03"')
        && str_contains($indexHtml, 'data-c5-past-nights')
        && str_contains($indexHtml, 'class="artist-list"'),
    'Composed C05 home must include the CMS-backed Nights/Artists board'
);
$assert(is_file($root . '/assets/brvtal-logo-640.webp') && is_file($root . '/assets/brvtal-logo-886.webp'), 'selected logo WebP derivatives must exist');
$assert(is_file($root . '/assets/flyers/genesis-640.webp') && is_file($root . '/assets/flyers/genesis-886.webp'), 'selected Genesis WebP derivatives must exist');

// Home LCP discovery and visibility: fetch early and never let intro motion hide the measured image.
$desktopPreloadNeedle = '<link data-brvtal-lcp-preload="desktop" rel="preload" as="image" href="assets/brvtal-logo-640.webp" imagesrcset="assets/brvtal-logo-640.webp 640w, assets/brvtal-logo-886.webp 886w" imagesizes="(min-width: 1239px) 520px, 42vw" type="image/webp" media="(min-width: 901px)" fetchpriority="high">';
$mobilePreloadNeedle = '<link data-brvtal-lcp-preload="mobile" rel="preload" as="image" href="assets/brvtal-logo.jpeg" media="(max-width: 900px)" fetchpriority="high">';
$criticalVisibility = '<style data-brvtal-lcp-visible>.hero-logo-wrap{opacity:1!important}</style>';
$coreCssNeedle = '<link rel="stylesheet" href="css/style.css">';
$lcpFixture = '<html><head>' . $coreCssNeedle . '</head><body><img src="assets/brvtal-logo.jpeg"></body></html>';
$lcpFixture = brvtal_public_preload_home_lcp($lcpFixture);
$lcpFixture = brvtal_public_keep_home_lcp_visible($lcpFixture);
$desktopPreloadPosition = strpos($lcpFixture, $desktopPreloadNeedle);
$mobilePreloadPosition = strpos($lcpFixture, $mobilePreloadNeedle);
$visibilityPosition = strpos($lcpFixture, $criticalVisibility);
$coreCssPosition = strpos($lcpFixture, $coreCssNeedle);
$assert(str_contains($indexPhp, 'brvtal_public_preload_home_lcp($html)'), 'Home renderer must apply the LCP preload helper before later asset transforms');
$assert(str_contains($indexPhp, 'brvtal_public_keep_home_lcp_visible($html)'), 'Home renderer must keep the LCP visible before later asset transforms');
$assert($desktopPreloadPosition !== false && $coreCssPosition !== false && $desktopPreloadPosition < $coreCssPosition, 'desktop WebP LCP preload must appear before core style.css');
$assert($mobilePreloadPosition !== false && $coreCssPosition !== false && $mobilePreloadPosition < $coreCssPosition, 'mobile JPEG LCP preload must appear before core style.css');
$assert($visibilityPosition !== false && $coreCssPosition !== false && $visibilityPosition < $coreCssPosition, 'critical LCP visibility style must appear before core style.css');
$assert(str_contains($criticalVisibility, 'opacity:1!important'), 'critical LCP visibility must override normal inline animation opacity');
$assert(substr_count($lcpFixture, $desktopPreloadNeedle) === 1, 'Home LCP helper must add exactly one desktop preload');
$assert(substr_count($lcpFixture, $mobilePreloadNeedle) === 1, 'Home LCP helper must add exactly one mobile preload');
$assert(substr_count($lcpFixture, $criticalVisibility) === 1, 'Home LCP visibility helper must add exactly one critical style');
$assert(brvtal_public_preload_home_lcp($lcpFixture) === $lcpFixture, 'Home LCP preload helper must be idempotent');
$assert(brvtal_public_keep_home_lcp_visible($lcpFixture) === $lcpFixture, 'Home LCP visibility helper must be idempotent');
$lcpFixture = brvtal_public_version_assets($lcpFixture, 'abc1234');
$assert(substr_count($lcpFixture, 'assets/brvtal-logo.jpeg?v=abc1234') === 2, 'mobile preload and hero fallback must resolve to the exact same deploy-versioned logo URL');
$assert(str_contains($lcpFixture, 'assets/brvtal-logo-640.webp?v=abc1234 640w'), 'desktop LCP imagesrcset must receive deploy versioning');
$assert(str_contains($lcpFixture, 'assets/brvtal-logo-886.webp?v=abc1234 886w'), 'desktop LCP imagesrcset must version every candidate');

// Tiny Home-only Hero CSS is critical but should not incur separate render-blocking requests.
$heroCssFixture = '<html><head>'
    . '<link rel="stylesheet" href="css/style.css">'
    . '<link rel="stylesheet" href="css/hero-slider.css">'
    . '<link rel="stylesheet" href="css/hero-slider-v2.css" data-hero-v2-public="1">'
    . '</head></html>';
$heroCssFixture = brvtal_public_inline_stylesheets($heroCssFixture, [
    'css/hero-slider.css',
    'css/hero-slider-v2.css',
]);
$assert(str_contains($indexPhp, 'brvtal_public_inline_stylesheets($html'), 'Home renderer must inline the tiny critical Hero styles');
$assert(str_contains($heroCssFixture, 'data-brvtal-inline="css/hero-slider.css"'), 'base Hero Slider CSS must be inlined');
$assert(str_contains($heroCssFixture, 'data-brvtal-inline="css/hero-slider-v2.css"'), 'Hero Slider v2 CSS must be inlined');
$assert(!str_contains($heroCssFixture, 'href="css/hero-slider.css"'), 'base Hero CSS must not remain a blocking request');
$assert(!str_contains($heroCssFixture, 'href="css/hero-slider-v2.css"'), 'Hero v2 CSS must not remain a blocking request');
$assert(str_contains($heroCssFixture, 'href="css/style.css"'), 'core style.css must remain an external blocking stylesheet');
$assert(str_contains($heroCssFixture, '.brvtal-hero-slider'), 'inlined Hero CSS must contain the actual slider rules');
$assert(str_contains($heroCssFixture, '.brvtal-hero-layer'), 'inlined Hero v2 CSS must contain the layer rules');

// Migration-state controls are part of operations safety and therefore ride the always-on fast gate.
require __DIR__ . '/migrations-contract.php';

fwrite(STDOUT, "Project operations contract OK\n");
