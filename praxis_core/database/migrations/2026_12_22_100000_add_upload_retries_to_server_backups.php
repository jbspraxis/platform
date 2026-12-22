<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Uploads that failed are sent again by themselves (docs/BACKUPS.md 5): how often each file was, and when last. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_backups', function (Blueprint $table) {
            $table->unsignedSmallInteger('upload_tries')->default(0)->after('monthly_file_id')->comment('Times backups:check sent the file again');
            $table->timestamp('upload_tried_at')->nullable()->after('upload_tries');
        });
    }

    public function down(): void
    {
        Schema::table('server_backups', function (Blueprint $table) {
            $table->dropColumn(['upload_tries', 'upload_tried_at']);
        });
    }
};
