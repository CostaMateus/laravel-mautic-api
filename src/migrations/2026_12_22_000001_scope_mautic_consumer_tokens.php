<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mautic_consumer', static function (Blueprint $table): void {
            $table->string('connection', 191)->nullable();
            $table->string('connection_identity', 64)->nullable();
            $table->index([ 'connection', 'connection_identity', 'id' ], 'mautic_consumer_connection_idx');
        });
    }

    public function down(): void
    {
        Schema::table('mautic_consumer', static function (Blueprint $table): void {
            $table->dropIndex('mautic_consumer_connection_idx');
            $table->dropColumn([ 'connection', 'connection_identity' ]);
        });
    }
};
