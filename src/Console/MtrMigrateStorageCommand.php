<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;
use LibreNMS\Plugins\Mtr\Services\SnapshotStore;
use Throwable;

/**
 * Migrate MTR snapshots between storage backends (JSON / SQLite -> MySQL/MariaDB or SQLite)
 * and rebuild hourly & daily rollups (`mtr_rollups`).
 */
final class MtrMigrateStorageCommand extends Command
{
    protected $signature = 'mtr:migrate-storage
        {--from=auto : Source backend (auto|json|sqlite|mysql)}
        {--to=mysql : Destination backend (mysql|sqlite|json)}
        {--dry-run : Count and validate source rows without writing to destination}
        {--switch-settings : Automatically update LibreNMS MTR Settings storage_driver to --to after migration}';

    protected $description = 'Migrate LibreNMS-MTR snapshots between JSON, SQLite WAL, and MySQL/MariaDB backends and rebuild rollups';

    public function handle(): int
    {
        $fromOpt = strtolower(trim((string) $this->option('from')));
        $toOpt = strtolower(trim((string) $this->option('to')));
        $dryRun = (bool) $this->option('dry-run');
        $switchSettings = (bool) $this->option('switch-settings');

        if (! in_array($toOpt, ['mysql', 'sqlite', 'json'], true)) {
            $this->error("Invalid --to backend '{$toOpt}'. Use mysql, sqlite, or json.");

            return self::FAILURE;
        }

        if ($fromOpt === 'auto') {
            $fromOpt = SnapshotStore::hasSqliteDriver() ? 'sqlite' : 'json';
        }
        if ($fromOpt === $toOpt) {
            $this->warn("Source and destination backends are both '{$toOpt}'. Nothing to migrate.");

            return self::SUCCESS;
        }

        if ($toOpt === 'mysql' && ! SnapshotStore::hasMysqlConnection()) {
            $this->error('MySQL/MariaDB connection is not available in Laravel DB::connection().');

            return self::FAILURE;
        }
        if ($toOpt === 'sqlite' && ! SnapshotStore::hasSqliteDriver()) {
            $this->error('PHP pdo_sqlite extension is not installed. Install php-sqlite3 first.');

            return self::FAILURE;
        }

        try {
            $source = new SnapshotStore(null, $fromOpt);
            $rows = $source->exportAllSnapshots();
            $total = count($rows);
            $this->info("Source [{$source->activeDriver()}]: found {$total} snapshot(s) to migrate to [{$toOpt}].");

            if ($dryRun) {
                $this->comment('Dry-run mode enabled — no changes written.');

                return self::SUCCESS;
            }

            $dest = new SnapshotStore(null, $toOpt);
            $migrated = 0;
            foreach ($rows as $row) {
                $dest->importSnapshot($row);
                $migrated++;
                if ($migrated % 250 === 0 || $migrated === $total) {
                    $this->line("  Migrated {$migrated}/{$total}...");
                }
            }

            $rollupsRebuilt = 0;
            if ($toOpt !== 'json') {
                $this->line('Rebuilding hourly & daily aggregated rollups (mtr_rollups)...');
                $rollupsRebuilt = $dest->rebuildRollups();
            }

            $info = $dest->storageInfo();
            $this->info("Migration complete: {$migrated} snapshot(s) imported into [{$info['driver']}] ({$info['size_human']}, {$info['rollup_count']} rollup buckets from {$rollupsRebuilt} snapshots).");

            if ($switchSettings) {
                $all = SettingsStore::all(true);
                $all['storage_driver'] = $toOpt;
                if (SettingsStore::save($all)) {
                    $this->info("Updated plugin settings: storage_driver = '{$toOpt}'.");
                } else {
                    $this->warn("Migrated data successfully, but could not update plugins.settings automatically. Set Storage Backend to '{$toOpt}' in the Settings UI.");
                }
            } else {
                $this->comment("Next step: switch Storage Backend to '{$toOpt}' in Overview -> Plugins -> LibreNMS-MTR Settings (or re-run with --switch-settings).");
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Migration failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
