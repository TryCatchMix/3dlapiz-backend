<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->uuid('user_id')->nullable()->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();

            $table->string('guest_email')->nullable()->after('user_id');
            $table->string('guest_token_hash', 64)->nullable()->after('guest_email');
            $table->text('notes')->nullable()->after('shipping_method');
            $table->timestamp('terms_accepted_at')->nullable()->after('notes');

            $table->index('guest_email');
        });

        Schema::table('discount_code_uses', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });

        Schema::table('discount_code_uses', function (Blueprint $table) {
            $table->uuid('user_id')->nullable()->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();

            $table->string('email')->nullable()->after('user_id');
            $table->index(['discount_code_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::table('discount_code_uses', function (Blueprint $table) {
            $table->dropIndex(['discount_code_id', 'email']);
            $table->dropColumn('email');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['guest_email']);
            $table->dropColumn(['guest_email', 'guest_token_hash', 'notes', 'terms_accepted_at']);
        });
    }
};
