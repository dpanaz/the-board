<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::table('board_members')
            ->where('email', 'darrell@clubhouseoncastell.com')
            ->where('role', '!=', 'super_admin')
            ->update(['role' => 'admin', 'status' => 'active', 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Do not revoke access on rollback: the prior role is not known.
    }
};
