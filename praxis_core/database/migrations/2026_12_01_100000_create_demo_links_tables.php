<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Demo links (docs/DEMO_LINKS.md): a clickable concept on demo.jbspraxis.com/{slug}, opened only through a
 * personal link made in HQ › Leads and proposals › Demo links.
 *
 *   demos        one concept: its slug (the folder on demo.jbspraxis.com), its title, and the lead it was made for
 *   demo_links   one personal link: whom it is for, its token, when it ends, whether it was stopped or re-issued,
 *                and how often it has been opened
 *   demo_visits  one row per opening the gate reported: time, IP address, device and the user agent. Kept 90 days
 *                (demos:prune, daily), the owner's decision of 1 Dec 2026
 *
 * The first demo, Beyond The Greens, is added here, tied to its lead when HQ has one by that name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demos', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->string('slug', 40)->unique()->comment('The folder on demo.jbspraxis.com: lower case, digits and hyphens');
            $table->string('title', 150);
            $table->char('organization_id', 36)->nullable()->comment('The lead it was made for, if any');
            $table->boolean('is_active')->default(true)->comment('Off: every link of this demo answers "stopped"');
            $table->char('created_by', 36)->nullable();
            $table->timestamps();
        });

        Schema::create('demo_links', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('demo_id', 36);
            $table->char('token', 32)->unique()->comment('What the address carries: random, the only secret');
            $table->string('recipient_name', 150);
            $table->string('recipient_email', 190)->nullable();
            $table->string('recipient_phone', 40)->nullable();
            $table->char('organization_id', 36)->nullable()->comment('The lead this person belongs to, if any');
            $table->timestamp('expires_at')->comment('After this the gate shows the ended page');
            $table->timestamp('stopped_at')->nullable();
            $table->char('stopped_by', 36)->nullable();
            $table->char('replaced_by', 36)->nullable()->comment('The link that re-issued this one');
            $table->unsignedInteger('opens')->default(0);
            $table->timestamp('first_opened_at')->nullable();
            $table->timestamp('last_opened_at')->nullable();
            $table->string('last_ip', 45)->nullable()->comment('Cleared with the visits after 90 days');
            $table->string('last_device', 60)->nullable();
            $table->char('created_by', 36)->nullable();
            $table->timestamps();

            $table->index(['demo_id', 'created_at']);
        });

        Schema::create('demo_visits', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('demo_link_id', 36);
            $table->string('ip', 45)->nullable();
            $table->string('device', 60)->nullable()->comment('"iPhone · Safari", read from the user agent');
            $table->string('user_agent', 400)->nullable();
            $table->timestamp('created_at');

            $table->index(['demo_link_id', 'created_at']);
            $table->index('created_at');
        });

        $lead = DB::table('organizations')->where('name', 'like', '%Beyond The Greens%')
            ->whereNull('deleted_at')->orderBy('created_at')->value('id');

        DB::table('demos')->insert([
            'id' => (string) Str::uuid(),
            'slug' => 'btg',
            'title' => 'Beyond The Greens concept',
            'organization_id' => $lead,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_visits');
        Schema::dropIfExists('demo_links');
        Schema::dropIfExists('demos');
    }
};
