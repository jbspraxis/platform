<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| The third concept on demo.jbspraxis.com (docs/DEMO_LINKS.md §3): the NBET Ledger prototype, built with Xelux
| Consulting for the Nigerian Bulk Electricity Trading company (sample data with fictional names only), served
| from ~/demo_jbspraxis/sites/nbet/. Tied to the Xelux Consulting lead when it exists.
*/
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('demos')->where('slug', 'nbet')->exists()) {
            return;
        }

        $lead = DB::table('organizations')->where('name', 'like', '%Xelux%')
            ->whereNull('deleted_at')->orderBy('created_at')->value('id');

        DB::table('demos')->insert([
            'id' => (string) Str::uuid(),
            'slug' => 'nbet',
            'title' => 'The NBET Ledger prototype',
            'organization_id' => $lead,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('demos')->where('slug', 'nbet')->delete();
    }
};
