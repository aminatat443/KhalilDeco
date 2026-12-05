<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_attempts', function (Blueprint $table) {
            $table->foreignId('guest_cart_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
            $table->foreignId('api_cart_user_id')->nullable()->after('guest_cart_id')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payment_attempts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('api_cart_user_id');
            $table->dropConstrainedForeignId('guest_cart_id');
        });
    }
};
