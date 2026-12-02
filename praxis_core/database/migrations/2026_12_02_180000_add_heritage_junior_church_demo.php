<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| The second concept on demo.jbspraxis.com (docs/DEMO_LINKS.md §3): the Heritage Junior Church app for the
| Junior Church of RCCG Blessed Heritage Parish (children's check-in, safe pickup, teens follow-up), served
| from ~/demo_jbspraxis/sites/heritage/. Tied to its lead, added in HQ on 2 Dec 2026, when it exists.
*/
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('demos')->where('slug', 'heritage')->exists()) {
            return;
        }

        $lead = DB::table('organizations')->where('name', 'like', '%Blessed Heritage%')
            ->whereNull('deleted_at')->orderBy('created_at')->value('id');

        DB::table('demos')->insert([
            'id' => (string) Str::uuid(),
            'slug' => 'heritage',
            'title' => 'Heritage Junior Church concept',
            'organization_id' => $lead,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('demos')->where('slug', 'heritage')->delete();
    }
};
