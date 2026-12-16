<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('board_meetings', function (Blueprint $table): void {
            $table->index('ends_at', 'board_meetings_ends_at_index');
        });

        Schema::table('board_members', function (Blueprint $table): void {
            $table->index('status', 'board_members_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('board_meetings', function (Blueprint $table): void {
            $table->dropIndex('board_meetings_ends_at_index');
        });

        Schema::table('board_members', function (Blueprint $table): void {
            $table->dropIndex('board_members_status_index');
        });
    }
};
