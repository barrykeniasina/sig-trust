<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Printed QR cards (stage 2 of docs/qr-card-face-check-and-offline-kiosk.md).
//  - card_signing_keys: Ed25519 keys that sign card tokens. Separate from the wallet
//    issuer key so it can be rotated and handed to kiosks on its own. The private key is
//    encrypted with the application key; retired keys keep verifying until their cards expire.
//  - employee_cards: one row per printed card; at most one active card per employee.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_signing_keys', function (Blueprint $table) {
            $table->string('kid', 16)->primary();
            $table->string('public_key', 64); // base64url, 32 bytes
            $table->text('secret_key')->nullable(); // encrypted; null once destroyed
            $table->string('status', 20); // active | retired
            $table->dateTime('created_at', 3);
            $table->dateTime('retired_at', 3)->nullable();
        });
        DB::statement("ALTER TABLE card_signing_keys ADD CONSTRAINT ck_card_key_status CHECK (status IN ('active','retired'))");
        DB::statement("CREATE UNIQUE INDEX ux_card_key_active ON card_signing_keys(status) WHERE status = 'active'");

        Schema::create('employee_cards', function (Blueprint $table) {
            $table->string('card_id', 12)->primary();
            $table->string('employee_id', 50);
            $table->string('kid', 16);
            $table->string('status', 20); // active | cancelled | replaced
            $table->dateTime('issued_at', 3);
            $table->dateTime('expires_at', 3);
            $table->string('issued_by', 150);
            $table->dateTime('ended_at', 3)->nullable();
            $table->string('ended_by', 150)->nullable();
            $table->string('end_reason', 500)->nullable();
            $table->foreign('employee_id')->references('employee_id')->on('employees')->noActionOnDelete();
            $table->foreign('kid')->references('kid')->on('card_signing_keys')->noActionOnDelete();
            $table->index(['employee_id', 'status']);
            $table->index(['status', 'expires_at']);
        });
        DB::statement("ALTER TABLE employee_cards ADD CONSTRAINT ck_card_status CHECK (status IN ('active','cancelled','replaced'))");
        DB::statement("CREATE UNIQUE INDEX ux_employee_card_active ON employee_cards(employee_id) WHERE status = 'active'");
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_cards');
        Schema::dropIfExists('card_signing_keys');
    }
};
