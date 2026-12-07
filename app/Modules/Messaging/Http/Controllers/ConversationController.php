<?php

namespace App\Modules\Messaging\Http\Controllers;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Messaging\Actions\ChangeConversationAiState;
use App\Modules\Messaging\Actions\MarkConversationRead;
use App\Modules\Messaging\Exceptions\AiStateLocked;
use App\Modules\Messaging\Exceptions\ConversationNotFound;
use App\Modules\Messaging\Http\Requests\ListConversationsRequest;
use App\Modules\Messaging\Http\Requests\UpdateAiStateRequest;
use App\Modules\Messaging\Http\Resources\ConversationResource;
use App\Modules\Messaging\Http\Resources\InboxSummaryResource;
use App\Modules\Messaging\Policies\ConversationPolicy;
use App\Modules\Messaging\Support\ConversationViews;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantDb;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Скринька розмов з клієнтками в API майстра (арх. 4.7, 5.6, 7.4, 8.6.5; задача 2.1.3). Тенант — тенант токена
 * (tenant.token, транзакція на весь запит). Власниця бачить усі розмови, майстер студії — лише розмови своїх клієнток
 * (чужа розмова — 404). Повідомлення стрічки й відповідь майстра — ConversationMessageController.
 */
#[Group('Conversations')]
final class ConversationController
{
    /**
     * Скринька розмов.
     *
     * Розмови з клієнтками з усіх каналів, від найсвіжішої: з ким (`display_name`, `client`, `identity`), хто зараз
     * відповідає (`ai_state`, `ai_resume_at`, `pin_human`), чи клієнтка чекає на майстра (`needs_attention` і чому —
     * `handoff_reason`), непрочитане й останнє повідомлення. `filter=attention` — лише ті, що «Потребують уваги».
     * `staff` — розмови клієнток цього майстра (майстру студії — лише свій id, інакше 403; невідомий — 422). Сторінки
     * курсорні: наступна — з `cursor = meta.next_cursor`, доки він не стане `null`. Зміни приходять подією realtime
     * `conversation.message {conversation_id}`.
     *
     * @throws ValidationException
     */
    public function index(ListConversationsRequest $request, MemberDirectory $members, TenantDirectory $tenants, ConversationViews $views, DatabaseManager $db): AnonymousResourceCollection
    {
        $member = self::member($members);
        $filter = $request->filter();

        if ($filter->staffId !== null && ! (new ConversationPolicy)->viewStaff($member, $filter->staffId)) {
            throw new AccessDeniedHttpException;
        }

        if ($filter->staffId !== null && $tenants->staffMember($filter->staffId) === null) {
            throw ValidationException::withMessages(['staff' => __('conversations.errors.staff')]);
        }

        $connection = self::connection($db);
        $timezone = self::timezone($tenants, $member);
        $page = $views->page($connection, $member, $filter);
        $items = $views->views($connection, $member, array_values($page->items()));

        $page->through(fn (stdClass $row): ConversationResource => new ConversationResource($items[(string) $row->id], $timezone, $row));

        return ConversationResource::collection($page);
    }

    /**
     * Лічильники скриньки.
     *
     * Для бейджа вкладки «Розмови»: скільки розмов чекає на майстра (`attention`) і скільки з непрочитаним (`unread`) —
     * з тією самою видимістю, що й список.
     */
    public function summary(MemberDirectory $members, ConversationViews $views, DatabaseManager $db): InboxSummaryResource
    {
        return new InboxSummaryResource($views->summary(self::connection($db), self::member($members)));
    }

    /**
     * Розмова.
     *
     * Те саме, що елемент скриньки, — для екрана розмови й переходу зі сповіщення (`inbox.attention` несе
     * `conversation_id`): банер паузи AI, чим можна відповісти (`reply_channels`). Чужа розмова — 404.
     *
     * @throws NotFoundHttpException
     */
    public function show(string $conversation, MemberDirectory $members, TenantDirectory $tenants, ConversationViews $views, DatabaseManager $db): ConversationResource
    {
        $member = self::member($members);

        return self::resource($views, $tenants, $db, $member, $conversation);
    }

    /**
     * Прочитано.
     *
     * Майстер відкрив розмову: непрочитане скидається (лічильник спільний для студії). «Чекає на відповідь» лишається,
     * доки майстер не відповість чи не поверне AI. Повертає розмову.
     *
     * @throws NotFoundHttpException
     */
    public function read(string $conversation, MemberDirectory $members, TenantDirectory $tenants, ConversationViews $views, MarkConversationRead $read, DatabaseManager $db): ConversationResource
    {
        $member = self::member($members);
        $row = self::visibleRow($views, $db, $member, $conversation);

        $read->handle(self::connection($db), $member->tenantId, $conversation, is_string($row->client_id) ? $row->client_id : null);

        return self::resource($views, $tenants, $db, $member, $conversation);
    }

    /**
     * Пауза AI.
     *
     * Банер «Ви відповідаєте — AI на паузі до 16:20»: `state = ai_active` — «Повернути AI зараз» (AI відповість на
     * наступне повідомлення клієнтки, розмова більше не чекає на майстра); `state = human_active` — майстер веде розмову
     * сам: з `pin_human = true` — «Не повертати автоматично», без — AI на паузі 120 хв від цього моменту. Відповідь
     * майстра й так ставить паузу. AI, вимкнений захистом (`ai_state = ai_blocked`), звідси не повертається — 422.
     * Повертає розмову.
     *
     * @throws NotFoundHttpException
     * @throws ValidationException
     */
    public function aiState(string $conversation, UpdateAiStateRequest $request, MemberDirectory $members, TenantDirectory $tenants, ConversationViews $views, ChangeConversationAiState $change, DatabaseManager $db): ConversationResource
    {
        $member = self::member($members);
        self::visibleRow($views, $db, $member, $conversation);

        try {
            $change->handle(self::connection($db), $member->tenantId, $conversation, $request->state(), $request->pinHuman(), ActorKind::Staff, $member->staffId, $member->userId);
        } catch (ConversationNotFound) {
            throw new NotFoundHttpException;
        } catch (AiStateLocked) {
            throw ValidationException::withMessages(['state' => __('conversations.errors.ai_blocked')]);
        }

        return self::resource($views, $tenants, $db, $member, $conversation);
    }

    public static function member(MemberDirectory $members): Member
    {
        return $members->current() ?? throw new AccessDeniedHttpException;
    }

    public static function connection(DatabaseManager $db): Connection
    {
        return $db->connection(TenantDb::CONNECTION);
    }

    public static function timezone(TenantDirectory $tenants, Member $member): string
    {
        return $tenants->timezone($member->tenantId) ?? throw new NotFoundHttpException;
    }

    /**
     * Рядок розмови, яку учасник бачить; інакше 404.
     *
     * @throws NotFoundHttpException
     */
    public static function visibleRow(ConversationViews $views, DatabaseManager $db, Member $member, string $conversationId): stdClass
    {
        $row = $views->row(self::connection($db), $conversationId);

        if ($row === null || ! $views->visible($member, $row)) {
            throw new NotFoundHttpException;
        }

        return $row;
    }

    private static function resource(ConversationViews $views, TenantDirectory $tenants, DatabaseManager $db, Member $member, string $conversationId): ConversationResource
    {
        $view = $views->find(self::connection($db), $member, $conversationId) ?? throw new NotFoundHttpException;

        return new ConversationResource($view, self::timezone($tenants, $member));
    }
}
