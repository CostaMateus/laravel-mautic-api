<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration {
    public function up(): void
    {
        $this->schema()->create('mautic_contact_syncs', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('scope', 64)->index();
            $table->string('identity', 64)->unique();
            $table->string('database_identity', 64);
            $table->string('model_type', 100);
            $table->string('local_key', 255);
            $table->boolean('integer_key');
            $table->string('incarnation', 255);
            $table->string('mautic_connection', 100);
            $table->string('instance', 64);
            $table->unsignedBigInteger('remote_id')->nullable();
            $table->string('state', 32);
            $table->unsignedBigInteger('state_version')->default(1);
            $table->unsignedBigInteger('desired_revision')->default(0);
            $table->unsignedBigInteger('applied_revision')->default(0);
            $table->uuid('attempt')->nullable();
            $table->string('attempt_operation', 12)->nullable();
            $table->unsignedBigInteger('attempt_revision')->nullable();
            $table->unsignedBigInteger('attempt_version')->nullable();
            $table->timestamp('attempt_started_at')->nullable();
            $table->boolean('paused')->default(false);
            $table->boolean('removed_locally')->default(false);
            $table->boolean('delete_authorized')->default(false);
            $table->boolean('creation_authorized')->default(false);
            $table->string('error_code', 64)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->timestamp('retry_not_before')->nullable();
            $table->timestamps();
            $table->unique([ 'instance', 'remote_id' ]);
            $table->index([ 'state', 'desired_revision' ]);
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists('mautic_contact_syncs');
    }

    private function schema(): \Illuminate\Database\Schema\Builder
    {
        return app('db')->connection($this->getConnection())->getSchemaBuilder();
    }
};
