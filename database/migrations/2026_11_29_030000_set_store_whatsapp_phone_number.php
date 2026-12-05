<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->update(['shop_phone' => '76 932 19 02']);
    }

    public function down(): void
    {
        DB::table('settings')
            ->where('shop_phone', '76 932 19 02')
            ->update(['shop_phone' => null]);
    }
};
