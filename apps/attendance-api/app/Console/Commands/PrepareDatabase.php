<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Wait for SQL Server and create the attendance database if it does not exist. */
class PrepareDatabase extends Command
{
    protected $signature = 'sig:prepare-database {--wait=90 : seconds to wait for the server}';

    protected $description = 'Create the attendance database on SQL Server when missing';

    public function handle(): int
    {
        $database = config('database.connections.sqlsrv.database');
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $database)) {
            $this->error('Invalid database name');

            return self::FAILURE;
        }
        config(['database.connections.sqlsrv_master' => array_merge(config('database.connections.sqlsrv'), ['database' => 'master'])]);
        $deadline = time() + (int) $this->option('wait');
        while (true) {
            try {
                $master = DB::connection('sqlsrv_master');
                $master->select('SELECT 1 AS ok');
                break;
            } catch (\Throwable $e) {
                if (time() > $deadline) {
                    $this->error('SQL Server not reachable: '.$e->getMessage());

                    return self::FAILURE;
                }
                sleep(3);
                DB::purge('sqlsrv_master');
            }
        }
        if (! $master->selectOne('SELECT 1 AS ok FROM sys.databases WHERE name = ?', [$database])) {
            $master->unprepared("CREATE DATABASE [$database]");
            // Row-versioned reads so reports never block kiosk writes.
            $master->unprepared("ALTER DATABASE [$database] SET READ_COMMITTED_SNAPSHOT ON");
            $this->info("Created database $database");
        }
        DB::purge('sqlsrv_master');

        return self::SUCCESS;
    }
}
