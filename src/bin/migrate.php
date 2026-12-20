<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/Database.php';

function migrate(PDO $db): void
{
    // Connection-scoped lock is released when this CLI process exits.
    if ((int)$db->query("SELECT GET_LOCK('web_lab_migrate', 10)")->fetchColumn() !== 1) {
        throw new RuntimeException('Migration lock timeout');
    }
    $db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
        version VARCHAR(190) PRIMARY KEY,
        checksum CHAR(64) NOT NULL,
        applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB');
    $applied = $db->query('SELECT version, checksum FROM schema_migrations ORDER BY version')
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $files = glob(dirname(__DIR__, 2) . '/migrations/*.sql');
    if (!$files) {
        throw new RuntimeException('Missing migrations');
    }
    sort($files, SORT_STRING);
    $versions = array_map('basename', $files);
    if (array_slice($versions, 0, count($applied)) !== array_keys($applied)) {
        throw new RuntimeException('Migration history mismatch');
    }
    $record = $db->prepare('INSERT INTO schema_migrations (version, checksum) VALUES (?, ?)');
    foreach ($files as $i => $file) {
        $version = $versions[$i];
        $sql = file_get_contents($file);
        $hash = hash('sha256', $sql);
        if (isset($applied[$version])) {
            if ($hash !== $applied[$version]) {
                throw new RuntimeException("Changed migration: $version");
            }
            continue;
        }
        echo "Applying $version\n";
        $db->exec($sql);
        $record->execute([$version, $hash]);
    }
    echo "Schema up to date\n";
}

try {
    migrate(Database::connect());
} catch (Throwable $e) {
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . PHP_EOL);
    exit(1);
}
