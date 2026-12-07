<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Стрічка сповіщень майстра (арх. 4.10, 9.3). Створено в задачі 1.5.1: перші записи — звіт про витрати (usage.report) і
 * пороги кредитів (credits.low). Push (FCM), реєстрацію пристроїв і API стрічки (GET /notifications) додає задача 1.4.6.
 *
 * - type — вид сповіщення з арх. 9.3 (той самий перелік — App\Modules\Notifications\Enums\StaffNotificationType;
 *   тест звіряє CHECK з enum). Тихий push refresh у стрічку не пишеться.
 * - dedupe_key — необов'язковий ключ «не більше одного такого сповіщення користувачу»: звіт за день, поріг за період.
 * - title/body — готовий текст українською без ПД клієнтів (лише для типів, де це дозволяє арх. 9.3: ім'я й час);
 *   data — машинні поля для застосунку (id сутності, відсотки).
 */
return new class extends Migration
{
    public function up(): void
    {
        $types = [
            'appointment.created', 'appointment.pending', 'appointment.cancelled_by_client', 'appointment.rescheduled_by_client',
            'appointment.pending_overdue', 'inbox.attention', 'security.incident', 'agent.plan_ready', 'channel.problem',
            'credits.low', 'reminders.skipped', 'usage.report',
        ];

        Schema::create('staff_notifications', function (Blueprint $table) use ($types) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->tenantId()->constrained('tenants');
            $table->foreignUuid('user_id')->constrained('users');
            $table->enum('type', $types);
            $table->text('title');
            $table->text('body');
            $table->jsonb('data')->default(new Expression("'{}'::jsonb"));
            $table->text('dedupe_key')->nullable();
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('pushed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'user_id', 'created_at']);
            $table->tenantRls();
        });

        DB::statement(<<<'SQL'
            alter table staff_notifications
              add constraint staff_notifications_data_object check (jsonb_typeof(data) = 'object'),
              add constraint staff_notifications_text_length check (
                char_length(title) between 1 and 200 and char_length(body) between 1 and 1000),
              add constraint staff_notifications_dedupe_key_length check (dedupe_key is null or char_length(dedupe_key) between 1 and 200)
            SQL);

        DB::statement(<<<'SQL'
            create unique index staff_notifications_dedupe_unique
              on staff_notifications (tenant_id, user_id, dedupe_key) where dedupe_key is not null
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_notifications');
    }
};
