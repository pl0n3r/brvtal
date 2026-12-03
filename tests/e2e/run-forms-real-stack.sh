#!/usr/bin/env bash
set -euo pipefail
umask 077
if [[ $# == 0 || ( $# == 1 && "$1" == --rsvp ) ]]; then
  rsvp=0; [[ $# == 0 ]] || rsvp=1
  [[ "${GITHUB_ACTIONS:-}" == true || "${BRVTAL_FORMS_FIXTURE_LOCAL:-}" == 1 ]] || exit 1
  command -v docker >/dev/null && docker info >/dev/null
  scratch="$(mktemp -d)"
  image="brvtal-forms-stack-$$"
  trap 'docker image rm "$image" >/dev/null 2>&1 || true; rm -rf "$scratch"' EXIT
  mkdir "$scratch/source" "$scratch/evidence"
  git archive HEAD config api database ops templates partials scripts index.php tests/e2e js css discadmin assets | tar -x -C "$scratch/source"
  [[ ! -e "$scratch/source/config/config.php" ]] || exit 1
  cat > "$scratch/Dockerfile" <<'DOCKERFILE'
FROM node:22-bookworm-slim AS browser
RUN npm install --prefix /opt/forms-browser --ignore-scripts --no-audit --no-fund --save-exact playwright-core@1.63.0
FROM php:8.5-cli-bookworm
COPY --from=browser /usr/local/bin/node /usr/local/bin/node
COPY --from=browser /opt/forms-browser /opt/forms-browser
RUN apt-get update && apt-get install -y --no-install-recommends mariadb-server mariadb-client openssl libcurl4-openssl-dev libonig-dev ca-certificates chromium libnss3-tools \
    && docker-php-ext-install curl pdo_mysql mbstring && rm -rf /var/lib/apt/lists/*
DOCKERFILE
  docker build --pull -q -t "$image" "$scratch" >/dev/null
  docker run --rm --network none --read-only --security-opt no-new-privileges --pids-limit 384 --memory 2048m --cpus 2 \
    --mount "type=bind,source=$scratch/source,target=/source,readonly" \
    --mount "type=bind,source=$scratch/evidence,target=/evidence" \
    --tmpfs /tmp:rw,exec,mode=1777 --tmpfs /fixture:rw,mode=0700 \
    -e HTTPS_PROXY= -e HTTP_PROXY= -e ALL_PROXY= -e NO_PROXY='*' \
    -e https_proxy= -e http_proxy= -e all_proxy= -e no_proxy='*' \
    -e BRVTAL_FORMS_ISOLATED=1 -e BRVTAL_FORMS_RSVP_ONLY="$rsvp" "$image" bash /source/tests/e2e/run-forms-real-stack.sh --inside
  if [[ "$rsvp" == 1 ]]; then
    mkdir -p artifacts/rsvp-2170
    for width in 390 1440; do
      for stage in before editor active full inbox; do
        file="$stage-$width.png"; [[ -s "$scratch/evidence/$file" && ! -L "$scratch/evidence/$file" ]]
        cp "$scratch/evidence/$file" "artifacts/rsvp-2170/$file"
      done
    done
    echo "BRVTAL_RSVP_REAL_STACK_PASS"; exit 0
  fi
  target="artifacts/forms-2078"
  mkdir -p "$target"
  for width in 390 1440; do
    for stage in contact inbox cms-v1 cms-v2 cms-history; do
      file="$stage-$width.png"
      [[ -s "$scratch/evidence/$file" && ! -L "$scratch/evidence/$file" ]]
      cp "$scratch/evidence/$file" "$target/$file"
    done
  done
  echo 'BRVTAL_FORMS_REAL_STACK_PASS: browser contact, CMS v1/v2, durable identity, owner inbox, retry and signed webhook'
  exit 0
fi
[[ $# == 1 && "$1" == --inside && "$BRVTAL_FORMS_ISOLATED" == 1 && -f /.dockerenv ]] || exit 1
[[ "$(ls /sys/class/net)" == lo ]] || exit 1
if awk 'NR>1 && $2=="00000000" {found=1} END {exit !found}' /proc/net/route; then exit 1; fi
if [[ "${BRVTAL_FORMS_RSVP_ONLY:-0}" == 1 ]]; then
  export BRVTAL_TEST_DB_NAME=brvtal_test_forms BRVTAL_TEST_DB_HOST=127.0.0.1 BRVTAL_INTEGRATION_TESTS=1
  export DB_NAME="${BRVTAL_TEST_DB_NAME}_submit_$(openssl rand -hex 4)"
  [[ "$DB_NAME" =~ ^brvtal_test_forms_submit_[a-f0-9]{8}$ ]] || exit 1
else
  export DB_NAME="brvtal_test_forms_$(openssl rand -hex 6)"
  [[ "$DB_NAME" =~ ^brvtal_test_forms_[a-f0-9]{12}$ ]] || exit 1
fi
cp -a /source /tmp/app
cd /tmp/app
mkdir -p storage/logs storage/rate_limits /tmp/sessions /tmp/db
mariadb-install-db --no-defaults --datadir=/tmp/db --auth-root-authentication-method=normal --skip-test-db --user=root >/fixture/db-init.log 2>&1
mariadbd --no-defaults --user=root --datadir=/tmp/db --socket=/tmp/forms.sock --pid-file=/tmp/forms.pid \
  --bind-address=127.0.0.1 --port=3306 --skip-name-resolve >/fixture/db.log 2>&1 &
db_pid=$!
trap 'kill "$db_pid" 2>/dev/null || true' EXIT
for _ in $(seq 1 60); do
  mariadb-admin --no-defaults --socket=/tmp/forms.sock -uroot ping >/dev/null 2>&1 && break
  sleep 0.25
done
root=(mariadb --no-defaults --socket=/tmp/forms.sock -uroot)
"${root[@]}" -e "CREATE DATABASE $DB_NAME CHARACTER SET utf8mb4; CREATE USER 'fixture'@'127.0.0.1' IDENTIFIED BY 'fixture'; GRANT ALL ON $DB_NAME.* TO 'fixture'@'127.0.0.1';"
sed -e "s/CREATE DATABASE IF NOT EXISTS brvtal /CREATE DATABASE IF NOT EXISTS $DB_NAME /" -e "s/^USE brvtal;/USE $DB_NAME;/" database/schema.sql | "${root[@]}"
for migration in content_core_01 artist_collective_membership_01 releases_01 blog_01 blog_trash_01 seo_01 totp_foundation admin_activity_01 memories_01 memory_relations_01 \
  integration_secrets_01 ticketing_orders_01 buyer_auth_tokens_01 ticketing_reservations_01 ticketing_stages_01 ticketing_promos_01 ticketing_waitlist_01 \
  ticketing_entries_01 ticket_entry_secret_01 ticketing_webhook_01 ticketing_refund_events_01 ticketing_mail_outbox_01 ticket_mail_html_01 mail_templates_01 \
  ticketing_mail_history_01 zz_ticketing_wompi_reconcile_01 forms_entries_01 forms_registry_01 forms_management_01; do
  "${root[@]}" "$DB_NAME" < "database/migration_$migration.sql"
done
if [[ "${BRVTAL_FORMS_RSVP_ONLY:-0}" == 1 ]]; then
  for migration in forms_rsvp_01 event_visibility_01 event_timetable_01; do
    "${root[@]}" "$DB_NAME" < "database/migration_$migration.sql"
  done
fi
printf '{}\n' > /fixture/approvals.json
cat > config/config.php <<'PHP'
<?php
return [
 'app'=>['base_url'=>'https://127.0.0.1:4444','timezone'=>'America/Bogota','debug'=>false],
 'db'=>['host'=>'127.0.0.1','port'=>3306,'name'=>getenv('DB_NAME'),'user'=>'fixture','pass'=>'fixture','charset'=>'utf8mb4'],
 'security'=>['csrf_key'=>str_repeat('c',32),'encryption_key'=>str_repeat('e',32),'integration_secret_master_key'=>str_repeat('a',64)],
 'contact'=>['capture'=>['enabled'=>true,'privacy_approved'=>true,'notice_version'=>'fixture','retention_days'=>2,'retention_policy_key'=>'fixture']],
 'ticketing'=>['mail'=>['webhook_secret'=>'whsec_'.base64_encode(str_repeat('s',32))]],
 'forms'=>['admin_read_enabled'=>true,'privacy_approved'=>true,'admin_manage_enabled'=>true,'admin_definition_enabled'=>true,
  'public_submit_enabled'=>true,'rsvp_fixture'=>getenv('BRVTAL_FORMS_RSVP_ONLY')==='1','public_submit_policies'=>json_decode(file_get_contents('/fixture/approvals.json'),true,16,JSON_THROW_ON_ERROR),
  'notifications'=>['enabled'=>true,'privacy_approved'=>true,'recipient'=>'forms@brvtal.invalid']],
];
PHP
export BRVTAL_TICKET_MAIL_MODE=mock BRVTAL_TICKET_MAIL_TESTING=1 BRVTAL_TICKET_MAIL_API_KEY=fixture_only
export BRVTAL_TICKET_MAIL_DOMAIN=brvtal.invalid BRVTAL_TICKET_MAIL_FROM=test@brvtal.invalid
php <<'PHP'
<?php
require 'config/bootstrap.php';
$q=db()->prepare('INSERT INTO admins(email,password_hash,name,staff_role,is_active) VALUES(?,?,?,?,1)');
foreach (['owner'=>'superadmin','staff'=>'admin'] as $name=>$role) {
    $q->execute([$name.'@example.invalid',password_hash('Forms synthetic password!',PASSWORD_DEFAULT),'Fixture '.$name,$role]);
}
PHP
openssl req -x509 -newkey rsa:2048 -sha256 -nodes -days 1 -subj '/CN=Forms Ephemeral CA' -keyout /fixture/ca.key -out /fixture/ca.pem >/dev/null 2>&1
openssl req -newkey rsa:2048 -sha256 -nodes -subj '/CN=localhost' -keyout /fixture/server.key -out /fixture/server.csr >/dev/null 2>&1
printf 'subjectAltName=DNS:localhost,IP:127.0.0.1\n' > /fixture/san.ext
openssl x509 -req -in /fixture/server.csr -CA /fixture/ca.pem -CAkey /fixture/ca.key -CAcreateserial \
  -days 1 -sha256 -extfile /fixture/san.ext -out /fixture/server.pem >/dev/null 2>&1
export HOME=/tmp/forms-browser-home
mkdir -p "$HOME/.pki/nssdb"
certutil -N --empty-password -d "sql:$HOME/.pki/nssdb"
certutil -A -d "sql:$HOME/.pki/nssdb" -n Forms-fixture-CA -t 'C,,' -i /fixture/ca.pem
cat > /fixture/router.php <<'PHP'
<?php
if ($_SERVER['REMOTE_ADDR'] !== '127.0.0.1' || ($_SERVER['HTTP_X_FIXTURE_TLS'] ?? '') !== '1') {
    http_response_code(403); exit;
}
$_SERVER['HTTPS']='on';
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if (getenv('BRVTAL_FORMS_RSVP_ONLY')==='1' && preg_match('~^/events/(fixture-rsvp-(?:390|1440))$~D',$path,$match)) {
    $_GET['type']='events'; $_GET['slug']=$match[1]; $path='/index.php';
}
if ($path==='/contact') { $_GET['page']='contact'; $path='/index.php'; }
if ($path==='/discadmin/') $path='/discadmin/index.php';
if (str_starts_with($path,'/api/index.php/')) $path='/api/index.php';
$script=realpath('/tmp/app'.$path);
if (!$script || !str_starts_with($script,'/tmp/app/') || !is_file($script)) { http_response_code(404); exit; }
if (!str_ends_with($script,'.php')) return false;
if (!preg_match('~^/(?:index\.php|discadmin/[a-zA-Z0-9_-]+\.php|api/[a-zA-Z0-9_/-]+\.php)$~D',$path)) {
    http_response_code(404); exit;
}
$_SERVER['SCRIPT_NAME']=$path;
$_SERVER['SCRIPT_FILENAME']=$script;
require $script;
PHP
cat > /fixture/worker.php <<'PHP'
<?php
require_once '/tmp/app/config/bootstrap.php';
require_once '/tmp/app/ops/ticketing-mail-worker.php';
require_once '/tmp/app/config/ticketing_mail_outbox.php';
require_once '/tmp/app/config/ticketing_wompi_reconcile.php';
require_once '/tmp/app/config/ticketing_issue_delivery.php';
$result=brvtal_ticket_mail_worker_cycle(
    static fn()=>['pdo'=>db(),'gate'=>brvtal_ticket_mail_worker_gate(brvtal_secret_value(...)),'forms_config'=>$GLOBALS['config']],
    static fn($pdo)=>brvtal_wompi_reconcile_next($pdo),
    static fn($pdo)=>brvtal_ticket_issue_process_next($pdo),
    static fn($pdo)=>brvtal_ticket_mail_deliver_one($pdo,static function($payload,$headers) {
        $keys=array_values(array_filter($headers,static fn($line)=>str_starts_with($line,'Idempotency-Key: ')));
        if (count($keys)!==1 || !in_array('Authorization: Bearer ',$headers,true)) throw new RuntimeException('FIXTURE_TRANSPORT');
        $file='/fixture/mail.jsonl'; $first=true;
        foreach (is_file($file) ? file($file,FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
            if (json_decode($line,true,16,JSON_THROW_ON_ERROR)['key']===$keys[0]) $first=false;
        }
        file_put_contents($file,json_encode(['key'=>$keys[0],'payload'=>$payload],JSON_THROW_ON_ERROR)."\n",FILE_APPEND|LOCK_EX);
        $provider=str_contains($keys[0],':contact_notify_bridge:') ? 'forms-fixture-delivered' : 'forms-fixture-'.hash('sha256',$keys[0]);
        return $first ? ['status'=>503,'body'=>'{}','retry_after'=>60] : ['status'=>200,'body'=>json_encode(['id'=>$provider],JSON_THROW_ON_ERROR)];
    })
);
echo json_encode($result,JSON_THROW_ON_ERROR);
exit($result['exit_code']);
PHP
PHP_CLI_SERVER_WORKERS=4 php -d session.save_path=/tmp/sessions -d sendmail_path=/bin/false -S 127.0.0.1:8080 -t /tmp/app /fixture/router.php >/fixture/php.log 2>&1 &
php_pid=$!
trap 'kill "$php_pid" "$db_pid" 2>/dev/null || true' EXIT
if ! node --test --test-reporter=tap tests/e2e/forms-real-stack.spec.mjs >/fixture/test.tap 2>&1; then
  grep -E '^# (FORMS_PHASE|fixture operation failed)' /fixture/test.tap >&2 || true
  exit 1
fi
grep -Fxq 'ok 1 - Forms real Contact and CMS stack' /fixture/test.tap
if [[ "${BRVTAL_FORMS_RSVP_ONLY:-0}" == 1 ]]; then
  grep -Fxq '# FORMS_RSVP_RECEIPT: private event, editor, signed submit, capacity, historical scoped inbox and export at 390 and 1440' /fixture/test.tap
  for width in 390 1440; do
    for stage in before editor active full inbox; do
      file="/evidence/$stage-$width.png"; [[ -s "$file" && ! -L "$file" ]]
      node -e 'const b=require("node:fs").readFileSync(process.argv[1]);if(b.length<24||b.subarray(0,8).toString("hex")!=="89504e470d0a1a0a"||b.readUInt32BE(16)!==Number(process.argv[2])||!b.readUInt32BE(20))process.exit(1)' "$file" "$width"
      chmod 0644 "$file"
    done
  done
  exit 0
fi
grep -Fxq '# FORMS_STACK_RECEIPT: contact and inbox verified, retry accepted, delivered webhook deduplicated' /fixture/test.tap
grep -Fxq '# FORMS_CMS_RECEIPT: published v1/v2, historical inbox, rollback, permissions, export and delivery verified' /fixture/test.tap
# Only export explicitly named synthetic captures; logs, secrets and the DB remain private.
for width in 390 1440; do
  for stage in contact inbox cms-v1 cms-v2 cms-history; do
    file="/evidence/$stage-$width.png"
    [[ -s "$file" && ! -L "$file" ]]
    node -e 'const b=require("node:fs").readFileSync(process.argv[1]);if(b.length<24||b.subarray(0,8).toString("hex")!=="89504e470d0a1a0a"||b.readUInt32BE(16)!==Number(process.argv[2])||b.readUInt32BE(20)===0)process.exit(1)' "$file" "$width"
    chmod 0644 "$file"
  done
done
echo 'FORMS_STACK_RECEIPT: contact and inbox verified, retry accepted, delivered webhook deduplicated'
echo 'FORMS_CMS_RECEIPT: published v1/v2, historical inbox, rollback, permissions, export and delivery verified'
