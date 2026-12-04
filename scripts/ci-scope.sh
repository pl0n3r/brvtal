#!/usr/bin/env bash

# Deterministic BRVTAL changed-file classifier.
# Source this file, then call:
#   brvtal_ci_classify_files "$changed_file_list" "$event_name"
# Results are exposed as BRVTAL_SCOPE_* shell variables.

brvtal_ci_scope_reset() {
  BRVTAL_SCOPE_FULL=false
  BRVTAL_SCOPE_RUN_DB=false
  BRVTAL_SCOPE_RUN_BROWSER=false
  BRVTAL_SCOPE_RUN_REALSTACK=false
  BRVTAL_SCOPE_RUN_WEBKIT=false
  BRVTAL_SCOPE_RUN_RECOVERY=false
  BRVTAL_SCOPE_RUN_PHP=false
  BRVTAL_SCOPE_RUN_JS=false
  BRVTAL_SCOPE_DEPLOY_BOUND=false
  BRVTAL_SCOPE_AREAS=""
}

brvtal_ci_scope_add_area() {
  local area="$1"
  case ",${BRVTAL_SCOPE_AREAS}," in
    *",${area},"*) ;;
    *) BRVTAL_SCOPE_AREAS="${BRVTAL_SCOPE_AREAS:+${BRVTAL_SCOPE_AREAS}, }${area}" ;;
  esac
}

brvtal_ci_classify_files() {
  local changed_file_list="${1:-}"
  local event_name="${2:-pull_request}"
  local file

  brvtal_ci_scope_reset

  if [[ "$event_name" == "workflow_dispatch" ]]; then
    BRVTAL_SCOPE_FULL=true
    BRVTAL_SCOPE_RUN_DB=true
    BRVTAL_SCOPE_RUN_BROWSER=true
    BRVTAL_SCOPE_RUN_REALSTACK=true
    BRVTAL_SCOPE_RUN_WEBKIT=true
    BRVTAL_SCOPE_RUN_RECOVERY=true
    BRVTAL_SCOPE_RUN_PHP=true
    BRVTAL_SCOPE_RUN_JS=true
  fi

  while IFS= read -r file; do
    [[ -z "$file" ]] && continue

    case "$file" in
      revision-juridica/*/*)
        # Bash case '*' crosses '/', so nested files must remain deploy-bound.
        BRVTAL_SCOPE_DEPLOY_BOUND=true
        ;;
      README.md|AGENTS.md|CLAUDE.md|.claude/settings.json|docs/*|readme/*|revision-juridica/00-LEEME.md|revision-juridica/aviso-privacidad.md|revision-juridica/canal-derechos.md|revision-juridica/paquete-completo.md|revision-juridica/politica-tratamiento.md|revision-juridica/registro-tratamientos.md|revision-juridica/retencion.md|revision-juridica/terminos-condiciones.md|tests/*|scripts/*|ops/factory/*|.github/*|decisiones.yml|.coderabbit.yaml|.sonarcloud.properties|phpstan.neon|rector.php|package.json|package-lock.json|playwright.config.mjs|.gitignore|.gitattributes|.editorconfig)
        ;;
      *)
        BRVTAL_SCOPE_DEPLOY_BOUND=true
        ;;
    esac

    case "$file" in
      # Each member can persist or publish authored state via DISCADMIN/API:
      # core event editor, draft recovery, lineup, workflow, set publication,
      # media mutations, releases and blog publishing. UI-only JS/CSS is excluded.
      discadmin/content-core.js|discadmin/editor-drafts.js|discadmin/content-core-lineup.js|discadmin/event-workflow.js|discadmin/set-publication-contract.js|discadmin/media-library.js|discadmin/releases.js|discadmin/blog.js)
        brvtal_ci_scope_add_area "DISCADMIN persistent editors"
        BRVTAL_SCOPE_RUN_DB=true
        BRVTAL_SCOPE_RUN_BROWSER=true
        BRVTAL_SCOPE_RUN_REALSTACK=true
        ;;
      discadmin/*.js|discadmin/*.css)
        brvtal_ci_scope_add_area "DISCADMIN UI"; BRVTAL_SCOPE_RUN_BROWSER=true ;;
      discadmin/*.php)
        brvtal_ci_scope_add_area "DISCADMIN PHP"; BRVTAL_SCOPE_RUN_BROWSER=true; BRVTAL_SCOPE_RUN_REALSTACK=true ;;
      discadmin/*)
        brvtal_ci_scope_add_area "DISCADMIN"; BRVTAL_SCOPE_RUN_BROWSER=true ;;
      api/contact.php|api/public*.php|api/hero-slider.php)
        brvtal_ci_scope_add_area "Public API"; BRVTAL_SCOPE_RUN_DB=true; BRVTAL_SCOPE_RUN_BROWSER=true; BRVTAL_SCOPE_RUN_REALSTACK=true ;;
      api/*)
        brvtal_ci_scope_add_area "API"; BRVTAL_SCOPE_RUN_DB=true; BRVTAL_SCOPE_RUN_REALSTACK=true ;;
      database/*)
        brvtal_ci_scope_add_area "Database/migrations"; BRVTAL_SCOPE_RUN_DB=true; BRVTAL_SCOPE_RUN_REALSTACK=true ;;
      config/version.php)
        brvtal_ci_scope_add_area "Product version" ;;
      config/public_*.php)
        brvtal_ci_scope_add_area "Public runtime config"; BRVTAL_SCOPE_RUN_DB=true; BRVTAL_SCOPE_RUN_BROWSER=true; BRVTAL_SCOPE_RUN_REALSTACK=true ;;
      config/*)
        brvtal_ci_scope_add_area "Runtime config"; BRVTAL_SCOPE_RUN_DB=true; BRVTAL_SCOPE_RUN_REALSTACK=true ;;
      js/*|css/*|index.php|index.html|sitemap.php|assets/*|uploads/*)
        brvtal_ci_scope_add_area "Public web"; BRVTAL_SCOPE_RUN_BROWSER=true ;;
      tests/integration/backup-recovery-rehearsal.php)
        brvtal_ci_scope_add_area "Recovery testing"; BRVTAL_SCOPE_RUN_DB=true; BRVTAL_SCOPE_RUN_RECOVERY=true ;;
      tests/integration/ticketing-checkout-guest.php)
        brvtal_ci_scope_add_area "Integration tests"; BRVTAL_SCOPE_RUN_DB=true; BRVTAL_SCOPE_RUN_REALSTACK=true ;;
      tests/integration/*)
        brvtal_ci_scope_add_area "Integration tests"; BRVTAL_SCOPE_RUN_DB=true ;;
      tests/e2e/wompi-provider-fixture.mjs|tests/e2e/run-ticketing-provider-fixture.sh)
        brvtal_ci_scope_add_area "Real-stack tests"; BRVTAL_SCOPE_RUN_REALSTACK=true ;;
      tests/e2e/*-real-stack.spec.mjs|tests/e2e/run-content-core-real-stack.sh|tests/e2e/run-ticketing-real-stack.sh)
        brvtal_ci_scope_add_area "Real-stack tests"; BRVTAL_SCOPE_RUN_REALSTACK=true ;;
      # This spec registers both a synthetic browser case and a real PHP/DB case.
      tests/e2e/discadmin-integral-event-artist-set.spec.mjs)
        brvtal_ci_scope_add_area "Real-stack tests"; BRVTAL_SCOPE_RUN_BROWSER=true; BRVTAL_SCOPE_RUN_REALSTACK=true ;;
      tests/e2e/discadmin-totp-login.spec.mjs)
        brvtal_ci_scope_add_area "Auth browser tests"; BRVTAL_SCOPE_RUN_BROWSER=true; BRVTAL_SCOPE_RUN_WEBKIT=true ;;
      tests/e2e/*)
        brvtal_ci_scope_add_area "Browser tests"; BRVTAL_SCOPE_RUN_BROWSER=true ;;
      playwright.config.mjs|package.json|package-lock.json)
        brvtal_ci_scope_add_area "Test tooling"; BRVTAL_SCOPE_RUN_DB=true; BRVTAL_SCOPE_RUN_BROWSER=true; BRVTAL_SCOPE_RUN_REALSTACK=true; BRVTAL_SCOPE_RUN_WEBKIT=true ;;
      .github/workflows/update-release-metadata.yml|scripts/ci-scope.sh)
        brvtal_ci_scope_add_area "CI/CD core"; BRVTAL_SCOPE_RUN_DB=true; BRVTAL_SCOPE_RUN_BROWSER=true; BRVTAL_SCOPE_RUN_REALSTACK=true; BRVTAL_SCOPE_RUN_WEBKIT=true; BRVTAL_SCOPE_RUN_RECOVERY=true ;;
      .github/*)
        brvtal_ci_scope_add_area "CI/CD" ;;
      .coderabbit.yaml|.sonarcloud.properties|phpstan.neon|rector.php)
        brvtal_ci_scope_add_area "Review/static analysis policy"; BRVTAL_SCOPE_RUN_PHP=true ;;
      decisiones.yml)
        brvtal_ci_scope_add_area "Factory decisions policy" ;;
      ops/factory/*)
        brvtal_ci_scope_add_area "Factory deploy adapters"; BRVTAL_SCOPE_RUN_DB=true; BRVTAL_SCOPE_RUN_RECOVERY=true; BRVTAL_SCOPE_RUN_PHP=true ;;
      scripts/*|tests/*.php)
        brvtal_ci_scope_add_area "Fast tests/tooling" ;;
      docs/*|readme/*|README.md|AGENTS.md)
        brvtal_ci_scope_add_area "Docs/operations" ;;
      *)
        brvtal_ci_scope_add_area "Other"; BRVTAL_SCOPE_RUN_DB=true; BRVTAL_SCOPE_RUN_BROWSER=true; BRVTAL_SCOPE_RUN_REALSTACK=true ;;
    esac

    case "$file" in
      config/backups.php|discadmin/backups.php|tests/backups-contract.php|tests/backup-recovery-rehearsal-contract.php)
        BRVTAL_SCOPE_RUN_DB=true; BRVTAL_SCOPE_RUN_RECOVERY=true ;;
    esac

    case "$file" in
      config/admin_auth.php|config/totp*.php|discadmin/totp*|discadmin/index.php|api/index.php|discadmin/ticketing-door.*|tests/e2e/ticketing-door.spec.mjs)
        BRVTAL_SCOPE_RUN_WEBKIT=true ;;
    esac

    case "$file" in
      config/version.php)
        ;;
      *.php|database/*|docs/privacidad/*|decisiones.yml)
        BRVTAL_SCOPE_RUN_PHP=true ;;
      package.json|package-lock.json|playwright.config.mjs|scripts/ci-scope.sh|scripts/php85-compatibility.sh|.github/workflows/update-release-metadata.yml)
        BRVTAL_SCOPE_RUN_PHP=true; BRVTAL_SCOPE_RUN_JS=true ;;
      *) ;;
    esac

    case "$file" in
      *.js|*.mjs|package.json|package-lock.json|playwright.config.mjs|scripts/ci-scope.sh|.github/workflows/update-release-metadata.yml)
        BRVTAL_SCOPE_RUN_JS=true ;;
      *) ;;
    esac

    case "$file" in
      README.md|AGENTS.md|docs/*|readme/*|*.md|*.css|*.html|assets/*|uploads/*|ops/factory/*|decisiones.yml|.coderabbit.yaml|.sonarcloud.properties|phpstan.neon|rector.php|.github/workflows/sonar-annotation-relay.yml|.github/workflows/production-*.yml)
        ;;
      *.php|*.js|*.mjs|database/*|package.json|package-lock.json|playwright.config.mjs|scripts/ci-scope.sh|scripts/php85-compatibility.sh|.github/workflows/update-release-metadata.yml)
        ;;
      *)
        BRVTAL_SCOPE_RUN_PHP=true
        BRVTAL_SCOPE_RUN_JS=true
        ;;
    esac
  done <<< "$changed_file_list"

  if [[ -z "$BRVTAL_SCOPE_AREAS" ]]; then
    BRVTAL_SCOPE_AREAS="None detected"
  fi
  return 0
}

brvtal_ci_scope_print() {
  printf 'full=%s\n' "$BRVTAL_SCOPE_FULL"
  printf 'run_db=%s\n' "$BRVTAL_SCOPE_RUN_DB"
  printf 'run_browser=%s\n' "$BRVTAL_SCOPE_RUN_BROWSER"
  printf 'run_realstack=%s\n' "$BRVTAL_SCOPE_RUN_REALSTACK"
  printf 'run_webkit=%s\n' "$BRVTAL_SCOPE_RUN_WEBKIT"
  printf 'run_recovery=%s\n' "$BRVTAL_SCOPE_RUN_RECOVERY"
  printf 'run_php=%s\n' "$BRVTAL_SCOPE_RUN_PHP"
  printf 'run_js=%s\n' "$BRVTAL_SCOPE_RUN_JS"
  printf 'deploy_bound=%s\n' "$BRVTAL_SCOPE_DEPLOY_BOUND"
  printf 'areas=%s\n' "$BRVTAL_SCOPE_AREAS"
}


if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  event_name="${1:-pull_request}"
  case "$event_name" in
    pull_request|push|workflow_dispatch) ;;
    *)
      printf 'Unsupported CI scope event: %s\n' "$event_name" >&2
      exit 2
      ;;
  esac

  brvtal_ci_classify_files "$(cat)" "$event_name"
  brvtal_ci_scope_print
fi
