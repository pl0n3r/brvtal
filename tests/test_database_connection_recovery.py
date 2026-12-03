"""Runtime regression: bounded, fail-closed DB connect recovery.

No production credentials, SQL or live DB connections are required.
"""
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]


def run_php(source: str) -> str:
    process = subprocess.run(
        ["php", "-r", source], cwd=ROOT, capture_output=True,
        text=True, check=False, timeout=8,
    )
    if process.returncode:
        raise AssertionError(f"PHP script failed: {process.stderr}")
    return process.stdout.strip()


BOOT = "require 'config/db_connect_recovery.php';"
TRANSIENT = (
    "$e = new PDOException('sensitive content not logged', 0);"
    "$e->errorInfo = ['HY000', 1040, 'sensitive detail'];"
)


class DatabaseConnectionRecoveryTests(unittest.TestCase):
    def test_bounded_connect_failure_recovery(self):
        result = run_php(
            BOOT + TRANSIENT
            + "$tries=0;$wait=[];"
            + "$result=brvtal_db_connect_with_recovery("
            + "function() use (&$tries,$e) {$tries++; if($tries===1) throw $e; return 'ready';},"
            + "function($time) use (&$wait) {$wait[]=$time;}, fn($max) => 0);"
            + "echo json_encode([$result,$tries,$wait]);"
        )
        self.assertEqual(result, '["ready",2,[100000]]')

        result = run_php(
            BOOT + TRANSIENT + "$tries=0;$wait=[];"
            + "try{brvtal_db_connect_with_recovery("
            + "function() use (&$tries,$e){$tries++;throw $e;},"
            + "function($t) use (&$wait){$wait[]=$t;}, fn($max) => 0);}catch(PDOException $caught){}"
            + "echo json_encode([$tries,$wait]);"
        )
        self.assertEqual(result, '[4,[100000,250000,600000]]')

    def test_per_account_connection_limit_is_recovered(self):
        # #2327: shared hosting rejects bursts with HY000/1226
        # (max_user_connections). It must be retried, not answered with 503.
        result = run_php(
            BOOT + "$e=new PDOException('x',0);$e->errorInfo=['HY000',1226,'private'];"
            + "$tries=0;$wait=[];"
            + "$r=brvtal_db_connect_with_recovery("
            + "function()use(&$tries,$e){$tries++; if($tries<3) throw $e; return 'ready';},"
            + "function($t)use(&$wait){$wait[]=$t;}, fn($max) => 0);"
            + "echo json_encode([$r,$tries,$wait]);"
        )
        self.assertEqual(result, '["ready",3,[100000,250000]]')

    def test_backoff_jitter_is_bounded(self):
        result = run_php(
            BOOT + TRANSIENT + "$wait=[];"
            + "try{brvtal_db_connect_with_recovery(function()use($e){throw $e;},"
            + "function($t)use(&$wait){$wait[]=$t;}, fn($max) => $max * 10);}catch(PDOException $c){}"
            + "$low=[];"
            + "try{brvtal_db_connect_with_recovery(function()use($e){throw $e;},"
            + "function($t)use(&$low){$low[]=$t;}, fn($max) => -5);}catch(PDOException $c){}"
            + "$real=[];"
            + "try{brvtal_db_connect_with_recovery(function()use($e){throw $e;},"
            + "function($t)use(&$real){$real[]=$t;});}catch(PDOException $c){}"
            + "echo json_encode([$wait,$low,$real]);"
        )
        import json
        high, low, real = json.loads(result)
        self.assertEqual(high, [150000, 375000, 900000])
        self.assertEqual(low, [100000, 250000, 600000])
        self.assertEqual(len(real), 3)
        for value, base in zip(real, (100000, 250000, 600000)):
            self.assertGreaterEqual(value, base)
            self.assertLessEqual(value, base + base // 2)
        self.assertLessEqual(sum(high), 1_500_000)

    def test_rejected_connection_codes_are_logged_without_message(self):
        result = run_php(
            "$logs=[];function brvtal_log($l,$m,$c=[]){global $logs;$logs[]=[$l,$c];}"
            + BOOT + "$e=new PDOException('secret',0);$e->errorInfo=['HY000',1226,'secret-detail'];"
            + "try{brvtal_db_connect_with_recovery(function()use($e){throw $e;},fn($t)=>null,fn($m)=>0);}"
            + "catch(PDOException $c){}echo json_encode($logs);"
        )
        self.assertNotIn('secret', result)
        self.assertIn('"driver_code":1226', result)
        self.assertIn('"sqlstate":"HY000"', result)
        self.assertIn('"attempt":3', result)

    def test_no_query_or_mutation_retry(self):
        # Credential failures, unknown errors, and SQL state 42 are not connection
        # transients. In each case exactly one invocation is allowed.
        for state, code in (("28000", 1045), ("HY000", 1045), ("42000", 1064),
                            ("HY000", 0), ("08S01", 9999)):
            result = run_php(
                BOOT + f"$e=new PDOException('secret',0);$e->errorInfo=['{state}',{code},'private'];"
                + "$tries=0;$wait=0;"
                + "try{brvtal_db_connect_with_recovery("
                + "function()use(&$tries,$e){$tries++;throw $e;},"
                + "function($t)use(&$wait){$wait++;});}catch(PDOException $caught){}"
                + "echo json_encode([$tries,$wait]);"
            )
            self.assertEqual(result, '[1,0]', (state, code))

        recovery = (ROOT / 'config/db_connect_recovery.php').read_text()
        auth = (ROOT / 'config/admin_auth.php').read_text()
        bootstrap = (ROOT / 'config/bootstrap.php').read_text()
        self.assertIn("brvtal_db_connect_with_recovery(static fn(): PDO => new PDO(", bootstrap)
        self.assertNotIn("->query(", recovery)
        self.assertNotIn("->execute(", recovery)
        self.assertNotIn("->prepare(", recovery)
        self.assertIn('return BRVTAL_ADMIN_AUTH_UNAVAILABLE;', auth)
        self.assertIn('$unavailable ? 503 : 401', auth)

    def test_isolated_content_ordering_fixture_copies_helper(self):
        sandbox = (ROOT / 'tests/content-ordering-contract.php').read_text()
        self.assertIn("'config/db_connect_recovery.php',", sandbox)

    def test_recovery_has_no_secret_logging_or_implicit_non_pdo_retry(self):
        result = run_php(
            BOOT + "$tries=0;$wait=0;"
            + "try{brvtal_db_connect_with_recovery("
            + "function()use(&$tries){$tries++;throw new RuntimeException('secret');},"
            + "function($t)use(&$wait){$wait++;});}catch(RuntimeException $caught){}"
            + "echo json_encode([$tries,$wait]);"
        )
        self.assertEqual(result, '[1,0]')
        source = (ROOT / 'config/db_connect_recovery.php').read_text()
        self.assertNotIn('$error->getMessage()', source)
        self.assertNotIn('$error->getTrace', source)
        self.assertNotIn('errorInfo[2]', source)
        self.assertIn('usleep($delay)', source)
        self.assertIn('BRVTAL_DB_CONNECT_RETRY_DELAYS_US = [100000, 250000, 600000]', source)


if __name__ == '__main__':
    unittest.main()
