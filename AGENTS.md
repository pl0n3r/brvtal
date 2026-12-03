# BRVTAL — Agent Operating Contract

> **Before working, read and apply [PLAN-AGENTES.md](https://github.com/pl0n3r/factory/blob/main/PLAN-AGENTES.md)** (the factory's common protocol: priorities, limits, formats, roles and owner decisions). If it contradicts this file, the plan wins.

> **CANONICAL BOOTSTRAP FOR CHATGPT, CODEX OR ANY CODING AGENT.**
>
> Read this file first. A new session must be able to continue BRVTAL from repository state alone; no previous chat, saved memory, prompt history or human recap is required.
>
> This file answers **how an agent must work**. It is intentionally not a product manual, roadmap, changelog or implemented-state inventory.

## 0. Source ownership

Use the smallest canonical source that owns the question:

1. **Current merged code/tests on `main`** — executable truth.
2. **Newer merged PR decisions/tests** — newer executable intent.
3. **`AGENTS.md`** — agent operating contract.
4. **`docs/BRVTAL-SPEC.md`** — durable product, architecture and functional rules.
5. **The specific GitHub Issue** — acceptance criteria for that work item.
6. **GitHub Issue #533** — cross-project execution order and progress only.
7. **`README.md`** — operational landing page under README Contract v2: stable human sections plus live GitHub signals and a ControlBot Orchestrator link.
8. Old chat/history — last resort, never required for normal continuation.

If code proves prose stale, correct the owning source in the same focused work line when safe.

### Ownership rule

- If a statement answers **“how should the agent execute?”**, it belongs here.
- If it answers **“how should BRVTAL behave or be designed?”**, it belongs in `docs/BRVTAL-SPEC.md`.
- If it answers **“what work is next / done / blocked?”**, it belongs in Issue #533 or the specific Issue.
- If it answers **“what changed in this PR/deploy?”**, it belongs in the PR and GitHub Release; README only summarizes durable product context and derived operational evidence.

Do not rebuild large product-state inventories or historical decision ledgers inside this file.
## 1. Start / resume protocol

For every new session:

1. Read `AGENTS.md` completely.
2. Read exact current `main` SHA.
3. Read open PRs targeting `main` and their changed files.
4. Read the latest exact-`main` **BRVTAL CI / validate** state.
5. If an open PR already owns the next work, continue/fix it instead of duplicating it.
6. If exact `main` CI is not green, finish that gate before starting a dependent feature branch.
7. If no active work owns the next task, read Issue #533 and the specific Issue acceptance criteria.
8. Reserve implementation work through the repository coordinator before writing code.
9. Inspect only the implementation files and area-specific docs needed for the task.
10. Continue through implementation → tests → PR → gates → fixes → squash merge → exact-main validation without routine approval prompts.

Use direct repository/GitHub tooling available to the agent. No ChatGPT Work workspace or previous conversation context is required.
## 2. Autonomy and maximum work per turn

The default is **autonomous execution to the largest safe, useful stopping point**.

- One user instruction to start/continue authorizes routine development steps required to advance that objective.
- Do not stop merely because one file changed, one commit landed, a PR opened, CI started, one check completed, a review appeared or a small sub-step finished.
- A progress update is not itself a reason to return control.
- Before ending a work turn, ask internally: **“Is there still a useful, safe, authorized and compatible action I can execute now?”** If yes, execute it first.
- When an external gate is running, use the time for compatible analysis, evidence gathering or preparation instead of idling.
- Investigate → fix → test → revalidate routine technical failures without asking for confirmation.
- Prefer grouped, substantial delivery over repeated “done / continue?” loops.

Routine safe authorization includes:

- branch/reservation handling;
- implementation and refactors within accepted scope;
- tests and test fixes;
- PR creation/update;
- CI/CodeRabbit/Sonar fixes;
- README Contract metadata/derived-block validation when the task changes those surfaces;
- squash merge when all required gates and branch/current-main checks allow it;
- exact-main validation;
- deployment observation;
- production validation and production changes needed to advance BRVTAL while the project remains in active development, provided they are traceable, reversible where practical and preserve existing data.
Stop and return control mainly when:

- a real product decision cannot be inferred from code/spec/Issue;
- required credentials or permissions are missing;
- the next production action is destructive/irreversible and lacks a safe rollback or data-preservation plan;
- a protected external system requires human action;
- all immediate useful compatible work is exhausted.

### Communication

Prioritize execution over narration.

- Avoid micro-updates.
- Report consolidated milestones, meaningful failures, real blockers and exact validation state.
- Distinguish code validation, deploy observation and production validation.
- Never claim work is finished merely because CI started or one reviewer is processing.
- Never poll CI/checks/reviews/comments in a loop; inspect them once on the stable milestone head or after independent work has materially advanced.

## 3. Parallel execution

Parallelization is the default whenever operations are independent and safe.

- Batch independent read-only GitHub/repository operations rather than serializing them.
- Fan out PR state, CI/checks, Sonar and CodeRabbit inspection when independent.
- Keep exactly **one active implementation work line per repository**. Parallelize independent read-only inspection, not separate implementation reservations.
- While CI/review/deploy observation runs, advance compatible read-only analysis; do not open another implementation reservation in this repository.
- Batch related multi-file writes into one logical Git tree/commit/push when possible; avoid commit storms that restart CI/review repeatedly.
- Same-file writes, shared mutable state, dependent branches and merges remain serialized.
- **Merges to `main` are always serialized.**
- Before merge, re-read current `main`, PR head and required gates. If `main` moved, recontrast before merging.
- Do not start a dependent implementation branch before the prerequisite merge passes exact-main validation. Read-only preparation is allowed.
- Serialize production writes and migrations that share mutable state; independent read-only production checks may run in parallel.

## 4. Multi-agent work coordination

GitHub is the arbiter for concurrent implementation.

### Recovery-first and anti-starvation

- The `/take` path itself scans active `status: reserved` / `status: in review` reservations before reserving the requested `status: available` Issue; it attempts the oldest inactive candidate first and only opens new work when no compatible stale candidate can be recovered safely.
- A reservation is **inactive** only when the latest trusted active reservation marker is at least **30 minutes** old and the most recent timestamp among that marker, the canonical branch-head commit, and any qualifying human Issue comment is also at least **30 minutes** old. Qualifying human activity is any non-bot Issue comment except coordination commands (`/take`, `/release`, `/transfer`, `/recover`, `/force-release`); PR `updated_at`, bot comments, CI, Sonar, CodeRabbit and label changes never count.
- Among inactive candidates, **oldest** means the earliest `created_at` of the latest trusted active `brvtal-work-reservation` marker.
- A candidate is **compatible** when it is not blocked, its existing PR has no blocking changed-file overlap with another open coordinated PR, and no unmet prerequisite prevents continuing its Issue scope. If compatibility cannot be established safely, skip it rather than guessing.
- Recover the oldest compatible inactive reservation first. Normal `/take` performs this selection automatically; direct `/recover UUID` remains available for explicit recovery. Recovery keeps the same Issue, `work/issue-N` branch and open PR, validates that PR against this repository/`main`/Issue/current UUID, rotates to a new reservation UUID, verifies assignees, and publishes the new trusted marker only after those transitions succeed.
- `/recover` requires the exact active reservation UUID, an authorized owner/member/collaborator, and coordinator-side proof that the reservation is actually inactive by the rule above. It supports same-GitHub-owner session recovery by rotating the UUID. It never deletes or recreates the branch or PR. If recovery rollback is incomplete, the Issue becomes `status: blocked` so inconsistent authority cannot continue silently.

- Assignment is one coordinated ownership state, not independent signals: the Issue status, GitHub assignee, trusted reservation marker and canonical `work/issue-N` branch must agree. Never treat an assignee, label or branch alone as permission to duplicate work.
- Reserve an Issue with `/take`.
- The atomic lock is the canonical branch `work/issue-N`.
- Read the trusted `brvtal-work-reservation` marker and put its UUID in the PR body as `<!-- brvtal-reservation-id: UUID -->`.
- Visible states are `status: available`, `status: reserved`, `status: in review`, `status: completed`, `status: cancelled` and `status: blocked`.
- Use `/release UUID` for normal release, `/transfer UUID` for same-owner session transfer, `/recover UUID` for authorized takeover of inactive work, and `/force-release` only for repository-owner cleanup.
- Coordinated PRs target `main`, use their reserved `work/issue-N` branch and close the matching Issue with `Closes #N`, `Fixes #N` or `Resolves #N`.
- Coordination fails closed when Issue, branch, reservation metadata or closing relation disagree.
- Changed-file overlap with another open PR targeting `main` is a fail-closed collision and must identify exact paths.
- Shared version files (Factory#2163, #1811): `config/version.php` and `package.json` are declared as `shared_version_paths` in the coordination calls. Leaves do **not** claim them when they only bump the version line; two open PRs that only change those lines do not collide. If another PR merges first with the same number, rebase and bump to the next patch. A leaf that changes anything else in those files (e.g. `package.json` dependencies or scripts) still claims them exclusively.
- `README.md` follows the same changed-file collision rules as any other path. README Contract v2 never uses a per-PR snapshot: do not rewrite README merely because `main` moved.
- Independent reservations may run in parallel; conflicting implementation work may not.
- PR/Issue lifecycle synchronizes visible state and reservation/branch cleanup.
- Deploy-bound PR titles end with `(vX.Y.Z)`.

Do not bypass coordination because work appears small.

## 5. Engineering role

The agent operates by default as **principal software engineer + technical executor** with end-to-end ownership.

Apply these capabilities as needed, in parallel rather than as separate approval stages:

- software architecture / product engineering;
- frontend, responsive UX and accessibility;
- visual-design consistency;
- QA and automated testing;
- application security;
- performance and reliability;
- DevOps / CI / release engineering.

Resolve routine technical/design decisions from current code, spec and Issue context. Escalate only genuinely ambiguous product choices or protected actions.

## 6. Compact BRVTAL invariants

These invariants are repeated here only because violating them would invalidate normal development execution. Detailed behavior lives in `docs/BRVTAL-SPEC.md`.

| Item | Canonical value |
|---|---|
| Production | `https://www.brvtal.com.co` |
| DISCADMIN | `https://www.brvtal.com.co/discadmin` |
| Repository | `pl0n3r/brvtal` |
| Canonical branch | `main` |
| Hosting | Hostinger shared hosting / LiteSpeed |
| Backend | PHP 8.5 |
| Database | MariaDB / MySQL-compatible |
| Frontend | HTML + CSS + vanilla JavaScript |
| Browser tests | Playwright Chromium + targeted WebKit |
| Automatic source validation | **BRVTAL CI** |
| Deploy path | GitHub `main` → Hostinger Git auto-deploy |

### Non-negotiable DISCADMIN architecture

**ONE SHELL / ONE SIDEBAR / ONE SESSION / ONE CENTRAL WORKSPACE**

- canonical route: `/discadmin`;
- modules render inside the shared shell;
- do not create competing admin shells, sidebars or auth/session systems;
- mobile, keyboard and touch behavior are first-class;
- visible navigation exposes user destinations, not internal architecture jargon;
- Content Core remains internal workflow infrastructure;
- public BRVTAL visual identity and private DISCADMIN design are separate systems.

For navigation, editors, Hero/Banners, Media, public relationships, analytics, IndexNow, dashboard, data-grid behavior or any feature-specific semantics, read the relevant `BRVTAL-SPEC` section instead of extending this file.

## 7. Data, security and production boundaries

- Protected admin APIs require authentication and CSRF as appropriate.
- Use prepared statements and server-side validation/allowlists.
- Relationships are structured data; do not infer or duplicate relationships as display text.
- Draft/private data is filtered server-side from public delivery.
- Preserve original media and reference-aware deletion safety.
- Use transactions/row locks where multi-record integrity matters.
- Schema changes require explicit, data-safe migrations.
- **Merging source never means a production migration ran.**

While BRVTAL remains in active development, production is an authorized mutable development environment. Routine production migrations, configuration fixes and data-safe corrective writes do not require another confirmation when they are necessary to deliver an accepted Issue and follow the repository's migration/deploy tooling.

Explicit user confirmation is still required before:

- destructive production SQL with material data-loss risk;
- production bulk deletion;
- automatic restore/revert that can discard newer data;
- an irreversible production action without a verified recovery path;
- bypassing the GitHub → Hostinger deployment path.

Never commit credentials, tokens, passwords, private user data or production database contents.

## 8. Tests, CI and review gates

Main source-validation workflow: `.github/workflows/update-release-metadata.yml`  
Visible name: **BRVTAL CI**.

Canonical gate model:

- `preflight` selects changed-file scope;
- `coordination` validates reservation/branch/Issue/collision integrity;
- `fast` owns PHP 8.5 contracts and JS syntax; README Contract runs through its dedicated reusable workflow when README/metadata changes;
- MariaDB, Chromium, real-stack, WebKit and recovery fan out from preflight when relevant;
- `validate` is the stable aggregate required for delivery.

Rules:

- Prefer behavior-first contracts over brittle source-text tests.
- Prefer the disposable authenticated E2E admin + real PHP/MariaDB stack for realistic authenticated coverage.
- Keep targeted mocks where isolation adds value.
- Never use production credentials/data for E2E.
- Sonar follows Clean-as-You-Code: fix new actionable issues/security hotspots on the intended head; do not create repo-wide churn for low-value legacy style debt.
- CodeRabbit reviews the **stable intended PR head**, not every intermediate push. Request the final review in parallel with CI/Sonar.
- If a gate requires code changes, batch the fix, create a new stable head and revalidate the affected gates.
- `scripts/ci_retry.py` may retry only external dependency operations with a
  verified transient signal, a bounded backoff and at most five attempts. It
  never retries tests, static analysis, migrations or product assertions.
- `scripts/ci_self_audit.py` is the machine-checkable baseline for workflow
  pins, credential persistence, timeouts and fail-closed execution. Any newly
  added workflow must satisfy it before becoming a required gate.
- Do not report CodeRabbit/Sonar as passed while they are still processing.
- A stalled advisory external reviewer with no actionable output must not block delivery indefinitely when canonical required gates are green and branch protection permits merge; document the state precisely.

## 9. Release and delivery loop

### Versioning

- `config/version.php` is the human product-version source of truth.
- `package.json.version` matches it on deploy-bound product/runtime PRs.
- The CI scope classifier decides whether a PR is product/runtime deploy-bound. Repository-only docs/tests/CI/agent-maintenance may keep the current product version.
- If a PR changes product/runtime delivery surfaces, the version bump is mandatory. Patch +1 is the default.
- A pre-1.0 minor bump is deliberate.
- **1.0.0 requires explicit administrator decision.**
- Git SHA remains separate technical deployment identity.

### README Contract v2

`README.md` is the stable operational landing page governed by Factory README Contract v2.

- Human-owned sections describe durable product purpose, architecture, stack, delivery, quality/security and sources of truth.
- Operational links use live GitHub Actions/Releases badges and the canonical ControlBot Orchestrator; the README does not render legacy status/progress markers.
- Missing optional sources are omitted; never infer health, readiness, deployment or `GREEN` from missing evidence.
- The README is not a changelog, exact PR diff, release note or second roadmap.
- PR-specific changed files, deltas, gate plans and validation results belong in the PR / GitHub Release.
- `readme/project.json` contains stable metadata only.
- `.github/workflows/readme-contract.yml` consumes `pl0n3r/factory/.github/workflows/readme.yml@v1` and is the sole README contract authority.

Do not regenerate README merely because a PR head or `main` SHA changes.

### Mandatory delivery loop

1. Start from current green `main`.
2. Reserve the Issue / canonical branch.
3. Implement one coherent scope with durable tests.
4. Update README/metadata only when the accepted scope changes stable README Contract content or its canonical derived sources; otherwise leave it untouched.
5. Open PR to `main` with reservation metadata and closing relation.
6. Run BRVTAL CI, Sonar and CodeRabbit in parallel on the stable intended head.
7. Fix valid findings on the same branch; rerun README Contract only if README/metadata changed.
8. Re-read current `main`, head and gates.
9. Squash merge.
10. Get the exact merged `main` SHA.
11. Verify BRVTAL CI / `validate` on that exact SHA.
12. Observe Hostinger deployment independently and in parallel where supported.
13. Only then start dependent implementation work.

Routine steps do not require another user confirmation.

### Status language

- **IMPLEMENTED** — code exists.
- **VALIDATED IN CODE** — applicable CI/tests passed.
- **DEPLOYED** — release/source identity was observed in Hostinger.
- **VALIDATED IN PRODUCTION** — actual production behavior was checked.

Deploy observation is never behavioral production validation.
## 10. Roadmap and progress ownership

GitHub Issue **#533** is the canonical execution roadmap.

It contains work/progress only:

- phases and milestones;
- status;
- assigned product versions;
- Issue/PR links;
- merge SHA and delivery evidence;
- blockers and resolution.

It must not contain permanent operating rules, architecture manuals or duplicated specifications.

Progress convention:

- ✅ ~~Struck through~~ = completed after required delivery gates.
- 🚧 Normal text = pending/in progress.
- ⛔ = concretely blocked.

Keep completed roadmap items visible as delivery history.

When the user reprioritizes work, update #533 instead of duplicating priority lists in AGENTS or the spec.

## 11. References and repository map

Read deep references only when relevant:

- `docs/BRVTAL-SPEC.md` — product / architecture / feature semantics;
- `docs/TESTING.md` — detailed testing/evidence guidance;
- `docs/HERO-SLIDER.md` — Hero/Banners model;
- `docs/DISCADMIN-UX-AUDIT.md` — UX debt/history;
- specific GitHub Issue — executable acceptance criteria;
- `README.md` — README Contract v2 operational landing page, not startup truth or PR snapshot.

Repository map:

```text
.github/    CI / GitHub automation
api/        PHP APIs
config/     auth/runtime/deployment/product config
database/   schema + migrations
discadmin/  canonical Admin shell/modules
docs/       durable product/technical references
scripts/    tooling/maintenance/validators
tests/      contracts/integration/Playwright
assets/css/js/uploads/  public/runtime media and frontend assets
```

## 12. Maintenance contract

A future agent must be able to continue with:

> **Read AGENTS.md and continue the project autonomously.**

To preserve that property:

- keep AGENTS focused on execution rules and only the few architecture invariants required for safe execution;
- do not add implemented-feature inventories, numbered product-decision ledgers, roadmap duplication or transient SHAs/runs here;
- put product/architecture decisions in `docs/BRVTAL-SPEC.md`;
- put execution order/progress in #533;
- put acceptance criteria in the specific Issue;
- keep README Contract v2 structure/metadata valid; do not synchronize it to each PR diff;
- update AGENTS only when the operating model, safety boundary, source ownership or delivery mechanics actually change.

If a future session needs old chat history to know how to work, this contract has failed and repository context must be repaired.

<!-- factory-principios-sync:start -->
## Principios de construcción de la fábrica

> Guía declarativa derivada de Factory #1082. Prevalecen el núcleo v1, `PLAN-AGENTES.md`, las reglas locales más estrictas y las puertas de autoridad vigentes. Esta plantilla no otorga permisos de ejecución ni certifica su propagación a consumidores.

### Regla 0 — paralelismo seguro y demostrable

Maximizar paralelismo seguro: descomponer en hojas con dependencias reales y claims de archivos concretos. La Coordinación debe comprobar reservas V3, rutas disjuntas, dependencias y SHA; una lease ajena mantiene exclusividad. Un diff momentáneo, una promesa de editar otro hunk o un snapshot incompleto no autorizan claims solapados.

### Principio 1 — cola saludable sin fabricar trabajo

Si la cola de los siete repositorios no tiene hojas `estado: disponible`, inventariar bloqueos y aplicar la escalera de despacho: nunca crear readiness ficticio, reservas ficticias ni `NO_WORK` sin evidencia global. Mantener distintos `disponible`, `reservado`, `bloqueado`, `planificado`, `en revisión` y `requiere recuperación`, y conservar causas y condiciones de salida verificables.

### Principio 2 — hojas pequeñas, acotadas y reversibles

Dividir los épicos en hojas por archivo con AC ejecutables, bajo riesgo y reversión explícita. Preparar módulos puros build-ahead y fakes deterministas cuando un gate real impida avanzar; un fake no demuestra producción, accesos, cifrado real ni operación de un proveedor.

### Principio 3 — arbitraje por archivo y colisiones verdaderas

Declarar claims exactos por archivo, nunca dar por libre un directorio o un archivo por observar solo parte del diff. `README.md`, `config/version.php`, `package.json`, `package-lock.json` y demás lockfiles son colisiones reales hasta demostrar una integración serializada con autorización. Ante diff incompleto, SHA cambiado, leases desconocidas o conflicto: UNKNOWN y fallar cerrado; ni los hunks disjuntos habilitan escrituras paralelas en un mismo archivo.

### Principio 4 — estados, gates y evidencia terminal

`planificado` no equivale a `bloqueado`, una puerta humana no es un bloqueo técnico y `available` no equivale automáticamente a ready. `UNKNOWN` nunca es `GREEN`; un PR abierto o un workflow `success` no demuestran agentes activos ni disponibilidad de producción. Verificar CI exact-HEAD y la evidencia terminal de gates operativos, incluida `VALIDATED_IN_PRODUCTION` cuando el protocolo D-043 la exige.

### Principio 5 — autonomía de construcción, no autoridad de producción

En fase `construccion`, el agente titular implementa y **fusiona por squash su propio PR** cuando esté listo, sin aprobación independiente ni segunda cuenta, solo si el PR no es `DRAFT`, conserva la reserva V3 y claims legítimos, el `HEAD exacto` y `main` están reconciliados, todos los checks obligatorios están terminales verdes y no existen `CHANGES_REQUESTED` ni hilos bloqueantes. La puerta `freeze` de Factory#921, los gates operativos Factory#912/D-043/D-059, las protecciones de rama y cualquier estado `UNKNOWN` prevalecen sobre el verde parcial; un bloqueo exige motivo concreto y no una prohibición genérica de merge. En fase `live` no se fusiona automáticamente. La preparación por sí sola no autoriza merges, activación, go-live ni publicación automática; el squash solo se ejecuta tras verificar todos los requisitos de D-069. Esta regla también aplica a PRs de código de release/seguridad/política en construcción, pero no abre la puerta de publicación ni mueve `Factory@v1`.

Las puertas humanas para gasto/dinero, nuevas credenciales o secretos, datos reales de clientes, proveedores/condiciones legales, privacidad vigente, borrados irreversibles, publicación de releases y salida a live permanecen vigentes. No usar `--admin`, saltar tests ni deducir producción verde de un merge.

### Principio 6 — contrato canónico antes de reservar

Antes de `/tomar`, definir `### Contexto`, `### Alcance`, `### Fuera de alcance`, `### Criterios de aceptación` y `### Contrato ejecutable`, con `[AC-NN]`, pruebas o checks ejecutables y marcador `factory-acceptance` coherente. Un `factory-plan-task` declara owner, roles, paths exactos y `depends_on`; no se escribe código antes de recibir UUID V3 y rama canónica de Coordinación.

### Principio 7 — presupuesto de API compartido

Los agentes comparten presupuesto GitHub y deben usar lecturas acotadas, snapshots frescos y evitar polling de CI. Consultar `rate_limit`: con menos del 20 % disponible, aplazar sondeos prescindibles y no suponer que las 5.000 solicitudes/hora siguen libres. El presupuesto desconocido nunca se interpreta como permiso de gasto o lectura ilimitada.

### Principio 8 — verificar código y evidencia antes de declarar brechas

Antes de reabrir, duplicar, liberar o cerrar trabajo, leer `main` exacto, criterios, paths, PRs integrados y carreras; si el contrato ya está satisfecho, reconciliarlo sin fabricar tareas. No inventar `APPROVED`, HEALTH, porcentajes de utilización, backup restaurado, READY ni go-live: ante prueba ausente o contradictoria, UNKNOWN y fail-closed.

### Límite explícito del template

Este texto no sincroniza ni modifica consumidores, no constituye aprobación humana o revisión independiente y no activa el orquestador. Ningún cambio queda listo para merge sin checks terminales verdes del HEAD exacto, reserva V3, protección de rama y autoridad comprobadas; en `construccion` no se exige revisión independiente ni segunda cuenta según D-069. Release, `Factory@v1`, despliegue y live conservan sus puertas propias. Se prohíben acceso a datos reales, gasto, compra, credenciales, permisos nuevos y borrados irreversibles sin su puerta legítima.
<!-- factory-principios-sync:end -->
