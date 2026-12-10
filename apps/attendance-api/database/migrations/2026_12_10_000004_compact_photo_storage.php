<?php

use App\Services\Photos\PhotoStore;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Photos took about 3.6 x their JPEG size: Laravel's encryption format (base64 in JSON in
// base64) in nvarchar columns (2 bytes per character). Re-encrypt them in the compact format
// (PhotoStore::encrypt, ASCII) and store them as varchar: about 1.33 x. The images themselves
// are unchanged.
return new class extends Migration
{
    private const COLUMNS = [['employee_photos', 'image'], ['card_clock_ins', 'photo']];

    public function up(): void
    {
        foreach (self::COLUMNS as [$table, $column]) {
            DB::table($table)->whereNotNull($column)->orderBy('id')->select(['id', $column])
                ->chunk(100, function ($rows) use ($table, $column) {
                    foreach ($rows as $row) {
                        if (! str_starts_with($row->$column, 'p1:')) {
                            DB::table($table)->where('id', $row->id)->update([
                                $column => PhotoStore::encrypt(PhotoStore::decryptValue($row->$column)),
                            ]);
                        }
                    }
                });
            DB::statement("ALTER TABLE $table ALTER COLUMN $column varchar(max) NULL");
        }
    }

    public function down(): void
    {
        // The compact values stay readable; only the column type is restored.
        foreach (self::COLUMNS as [$table, $column]) {
            DB::statement("ALTER TABLE $table ALTER COLUMN $column nvarchar(max) NULL");
        }
    }
};
