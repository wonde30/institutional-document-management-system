<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_events', function (Blueprint $table) {
            $table->string('idempotency_key', 100)->nullable()->after('occurred_at');
            $table->unique('idempotency_key', 'notification_events_uq_idempotency');
        });
    }

    public function down(): void
    {
        Schema::table('notification_events', function (Blueprint $table) {
            $table->dropUnique('notification_events_uq_idempotency');
            $table->dropColumn('idempotency_key');
        });
    }
};
