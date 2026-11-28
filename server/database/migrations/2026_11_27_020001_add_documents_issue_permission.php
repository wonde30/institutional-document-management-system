<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add 'documents.issue' permission to the permissions table.
 *
 * This permission gates the official issuance endpoint and automatic
 * distribution of issued documents to intended recipients.
 *
 * Safe to run on a live database — uses insertOrIgnore, never modifies
 * existing rows or drops/truncates any table.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            [
                'code'   => 'documents.issue',
                'name'   => 'Documents issue (official issuance & auto-distribution)',
                'description' => 'Allows an officer to officially issue a document version, '
                    . 'triggering automatic distribution to all configured primary (ለ) and CC (ግልባጭ) recipients.',
                'active' => 1,
            ],
        ]);
    }

    public function down(): void
    {
        // Only remove if no roles/users currently have this permission
        // to avoid breaking existing grants.
        $permId = DB::table('permissions')->where('code', 'documents.issue')->value('id');
        if (! $permId) {
            return;
        }

        $inUse = DB::table('role_permissions')->where('permission_id', $permId)->exists()
            || DB::table('user_permissions')->where('permission_id', $permId)->exists();

        if (! $inUse) {
            DB::table('permissions')->where('code', 'documents.issue')->delete();
        }
    }
};
