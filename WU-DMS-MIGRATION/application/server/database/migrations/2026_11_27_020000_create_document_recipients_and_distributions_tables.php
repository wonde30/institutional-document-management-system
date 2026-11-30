<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WU-DMS: Document Recipients & Automatic Distribution
 *
 * Creates two new tables:
 *
 *  document_recipients     — structured ለ / ግልባጭ recipients captured at draft time
 *  document_distributions  — per-recipient delivery record created at issuance
 *
 * No existing tables are dropped, truncated, or structurally modified.
 * All new FK references use existing tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ----------------------------------------------------------------
        // 1. document_recipients
        //    Records the intended primary (ለ) and CC (ግልባጭ) recipients
        //    at document preparation time (before issuance).
        // ----------------------------------------------------------------
        Schema::create('document_recipients', function (Blueprint $table) {
            $table->collation('utf8mb4_0900_as_cs');

            $table->id();
            $table->unsignedBigInteger('document_id');

            // 'to' = ለ (primary), 'cc' = ግልባጭ (informational copy)
            $table->string('recipient_type', 8);

            // Exactly one of unit_id / user_id must be set.
            // display_name is denormalised for rendering in letter preview
            // and PDF when the unit/user may no longer exist at print time.
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('display_name', 320)->nullable();

            // Order for rendering on the A4 letter
            $table->unsignedSmallInteger('sort_order')->default(0);

            $table->unsignedBigInteger('added_by');
            $table->dateTime('added_at', 6);

            // Indexes
            $table->index(['document_id', 'recipient_type'], 'doc_recipients_ix_1');
            $table->index('unit_id',   'doc_recipients_ix_2');
            $table->index('user_id',   'doc_recipients_ix_3');
            $table->index('added_by',  'doc_recipients_ix_4');

            // Prevent identical recipient appearing twice on same document with same type
            $table->unique(['document_id', 'recipient_type', 'unit_id', 'user_id'], 'doc_recipients_uq_1');

            // FK references
            $table->foreign('document_id', 'doc_recipients_fk_1')
                  ->references('id')->on('documents');
            $table->foreign('unit_id', 'doc_recipients_fk_2')
                  ->references('id')->on('organization_units');
            $table->foreign('user_id', 'doc_recipients_fk_3')
                  ->references('id')->on('users');
            $table->foreign('added_by', 'doc_recipients_fk_4')
                  ->references('id')->on('users');
        });

        // Check constraint: exactly one of unit_id / user_id must be set
        DB::statement(
            "ALTER TABLE `document_recipients` ADD CONSTRAINT `doc_recipients_ck_1`
             CHECK (
               ((`unit_id` IS NOT NULL AND `user_id` IS NULL) OR
                (`unit_id` IS NULL AND `user_id` IS NOT NULL))
             )"
        );

        // Check constraint: recipient_type must be 'to' or 'cc'
        DB::statement(
            "ALTER TABLE `document_recipients` ADD CONSTRAINT `doc_recipients_ck_2`
             CHECK (`recipient_type` IN ('to', 'cc'))"
        );

        // ----------------------------------------------------------------
        // 2. document_distributions
        //    Post-issuance delivery record. Created inside a transaction
        //    immediately after DocumentReleaseEvent.action = 'release'.
        //    Idempotent via unique (document_version_id, party_id, distribution_type).
        // ----------------------------------------------------------------
        Schema::create('document_distributions', function (Blueprint $table) {
            $table->collation('utf8mb4_0900_as_cs');

            $table->id();

            // The exact issued version that was distributed (immutable)
            $table->unsignedBigInteger('document_version_id');

            // CommunicationParty resolved from document_recipients
            $table->unsignedBigInteger('party_id');

            // 'to' = ለ, 'cc' = ግልባጭ
            $table->string('distribution_type', 8);

            // pending | delivered | read | acknowledged | failed
            $table->string('status', 20)->default('pending');

            // Who triggered distribution (issuing officer)
            $table->unsignedBigInteger('issued_by');

            // Timestamps
            $table->dateTime('issued_at', 6);
            $table->dateTime('delivered_at', 6)->nullable();
            $table->dateTime('read_at', 6)->nullable();
            $table->dateTime('acknowledged_at', 6)->nullable();
            $table->unsignedBigInteger('acknowledged_by')->nullable();

            // Retry support
            $table->unsignedTinyInteger('attempt_count')->default(0);
            $table->text('last_error')->nullable();

            // Idempotency key — prevents duplicate distribution on job retry
            $table->string('idempotency_key', 100);

            // Indexes
            $table->index(['document_version_id', 'distribution_type'], 'doc_dist_ix_1');
            $table->index('party_id',              'doc_dist_ix_2');
            $table->index('status',                'doc_dist_ix_3');
            $table->index('issued_by',             'doc_dist_ix_4');
            $table->index('issued_at',             'doc_dist_ix_5');

            // Unique delivery record per version + party + type
            $table->unique(['document_version_id', 'party_id', 'distribution_type'], 'doc_dist_uq_1');
            // Idempotency key must be globally unique
            $table->unique('idempotency_key', 'doc_dist_uq_2');

            // FK references
            $table->foreign('document_version_id', 'doc_dist_fk_1')
                  ->references('id')->on('document_versions');
            $table->foreign('party_id', 'doc_dist_fk_2')
                  ->references('id')->on('communication_parties');
            $table->foreign('issued_by', 'doc_dist_fk_3')
                  ->references('id')->on('users');
            $table->foreign('acknowledged_by', 'doc_dist_fk_4')
                  ->references('id')->on('users');
        });

        // Check constraint: distribution_type must be 'to' or 'cc'
        DB::statement(
            "ALTER TABLE `document_distributions` ADD CONSTRAINT `doc_dist_ck_1`
             CHECK (`distribution_type` IN ('to', 'cc'))"
        );

        // Check constraint: status values
        DB::statement(
            "ALTER TABLE `document_distributions` ADD CONSTRAINT `doc_dist_ck_2`
             CHECK (`status` IN ('pending', 'delivered', 'read', 'acknowledged', 'failed'))"
        );
    }

    public function down(): void
    {
        // Drop in reverse FK order
        Schema::dropIfExists('document_distributions');
        Schema::dropIfExists('document_recipients');
    }
};
