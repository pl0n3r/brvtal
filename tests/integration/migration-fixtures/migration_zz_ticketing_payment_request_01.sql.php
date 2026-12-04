<?php
declare(strict_types=1);

return static function (PDO $server, string $dsn, string $user, string $pass): void {
    $name = 'brvtal_test_payreq_schema_' . bin2hex(random_bytes(6));
    $server->exec('CREATE DATABASE ' . $name);
    try {
        $db = new PDO($dsn . ';dbname=' . $name,$user,$pass,[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,
        ]);
        migrations_it_assert($db->query('SELECT DATABASE()')->fetchColumn()===$name,'isolated capability schema');
        $directory = __DIR__ . '/../../../database/';
        $migration = 'migration_zz_ticketing_payment_request_01.sql';
        $path = $directory . $migration;
        $sql = (string)file_get_contents($path);
        $db->exec('CREATE TABLE ticket_orders (id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
        $db->exec('INSERT INTO ticket_orders VALUES (1),(2)');
        $proof = static fn(): array => brvtalMigrationSchemaProof($db,$migration);
        $disposition = static fn(): string => brvtalMigrationProofDisposition($migration,$proof());
        migrations_it_assert($disposition()==='apply','capability absent');
        brvtalMigrationAssertReconciliationSql($migration,$sql,$proof());
        $db->exec('CREATE TABLE ticket_payment_request_capabilities (token_hash CHAR(64) PRIMARY KEY)');
        migrations_it_assert($disposition()==='blocked','partial capability schema blocked');
        $db->exec('DROP TABLE ticket_payment_request_capabilities');
        brvtal_migration_apply_file($db,$directory . 'migration_schema_migrations_01.sql','ci');
        $receipt = brvtal_migration_apply_file($db,$path,'ci');
        migrations_it_assert($receipt['status']==='applied' && $disposition()==='baseline','complete capability proof');
        migrations_it_assert(brvtal_migration_apply_file($db,$path,'ci')['status']==='already_applied','migration replay');
        $db->exec($sql);
        migrations_it_assert((int)$db->query('SELECT COUNT(*) FROM ticket_orders')->fetchColumn()===2
            && (int)$db->query('SELECT COUNT(*) FROM ticket_payment_request_capabilities')->fetchColumn()===0,
            'no existing order mutation or backfill');
        $q = $db->prepare("INSERT INTO ticket_payment_request_capabilities
            (token_hash,order_id,purpose,expires_at_utc,actor_admin_id,created_at_utc) VALUES
            (?,?,'pay_order','2026-02-01',1,'2026-01-01')");
        $q->execute([str_repeat('a',64),1]);
        foreach ([[str_repeat('a',64),2],[str_repeat('b',64),1],[str_repeat('c',64),3]] as $row) {
            try {
                $q->execute($row);
                throw new RuntimeException('invalid capability accepted');
            } catch (PDOException $error) {
                migrations_it_assert($error->getCode()==='23000','unique hash/order or FK rejected');
            }
        }
        migrations_it_assert((int)$db->query('SELECT COUNT(*) FROM ticket_payment_request_capabilities')->fetchColumn()===1,
            'only original capability persisted');
    } finally {
        $server->exec('DROP DATABASE IF EXISTS ' . $name);
    }
};
