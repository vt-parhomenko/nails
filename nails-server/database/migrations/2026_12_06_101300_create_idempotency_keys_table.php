<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Ключі ідемпотентності (арх. 4.10, 7.8). Пишуться в транзакції запиту:
 *   INSERT … ON CONFLICT (tenant_id, scope, key) DO SELECT FOR UPDATE RETURNING *   (PG 19)
 * TTL 24 год; прибирає retention:prune за expires_at (арх. 9.6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->text('scope');
            $table->uuid('key');
            $table->uuid('request_id');
            $table->char('request_sha256', 64);
            $table->enum('status', ['in_progress', 'completed'])->default('in_progress');
            $table->smallInteger('response_status')->nullable();
            $table->jsonb('response_body')->nullable();
            $table->timestampTz('expires_at')->default(new Expression("now() + interval '24 hours'"));
            $table->timestampsTz();

            $table->unique(['tenant_id', 'scope', 'key']);
            $table->unique(['tenant_id', 'id']);
            $table->index('expires_at');
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table idempotency_keys
              add constraint idempotency_keys_request_sha256_format check (request_sha256 ~ '^[0-9a-f]{64}$'),
              add constraint idempotency_keys_response_status_check check (response_status between 100 and 599)
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
