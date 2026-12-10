<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Section belongs to brands (marques), not categories.
        Schema::table('brands', function (Blueprint $table) {
            if (!Schema::hasColumn('brands', 'section')) {
                $table->string('section', 20)->default('perfumes')->after('slug');
                $table->index(['is_active', 'section', 'position']);
            }
        });

        // Clean up if the previous (wrong) migration was applied.
        if (Schema::hasColumn('categories', 'section')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->dropIndex(['is_active', 'section', 'position']);
                $table->dropColumn('section');
            });
        }
    }

    public function down(): void
    {
        Schema::table('brands', function (Blueprint $table) {
            $table->dropIndex(['is_active', 'section', 'position']);
            $table->dropColumn('section');
        });
    }
};
