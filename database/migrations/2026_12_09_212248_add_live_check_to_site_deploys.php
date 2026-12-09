<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * After a push, whether the destination's public address shows the version sent (CheckStaticSiteLive):
     * checking, live or not_showing; null when there is no address to check.
     */
    public function up(): void
    {
        Schema::table('site_deploys', function (Blueprint $table) {
            $table->string('check_status', 16)->nullable();
            $table->string('check_message', 500)->nullable();
            $table->timestamp('checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('site_deploys', function (Blueprint $table) {
            $table->dropColumn(['check_status', 'check_message', 'checked_at']);
        });
    }
};
