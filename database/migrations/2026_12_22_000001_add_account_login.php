<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('merchants', function (Blueprint $table) {
            $table->foreignId('owner_user_id')
                ->nullable()
                ->unique()
                ->constrained('users')
                ->restrictOnDelete();
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->string('password')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('password');
        });

        Schema::table('merchants', function (Blueprint $table) {
            $table->dropForeign(['owner_user_id']);
            $table->dropUnique(['owner_user_id']);
            $table->dropColumn('owner_user_id');
        });
    }
};
