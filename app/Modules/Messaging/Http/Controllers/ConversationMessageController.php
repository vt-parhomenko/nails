<?php

namespace App\Modules\Messaging\Http\Controllers;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Messaging\Actions\SendStaffReply;
use App\Modules\Messaging\Data\StaffReply;
use App\Modules\Messaging\Exceptions\ConversationNotFound;
use App\Modules\Messaging\Exceptions\ReplyChannelUnavailable;
use App\Modules\Messaging\Http\Problems\ChannelUnavailable;
use App\Modules\Messaging\Http\Requests\ListMessagesRequest;
use App\Modules\Messaging\Http\Requests\SendMessageRequest;
use App\Modules\Messaging\Http\Resources\MessageResource;
use App\Modules\Messaging\Support\ConversationViews;
use App\Modules\Tenants\Contracts\TenantDirectory;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use stdClass;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Стрічка розмови й відповідь майстра (арх. 4.7, 7.4, 7.8, 8.6.4, 9.2; задача 2.1.3). Видимість — як у скриньці
 * (ConversationController): чужа розмова — 404.
 */
#[Group('Conversations')]
final class ConversationMessageController
{
    /**
     * Повідомлення розмови.
     *
     * Стрічка від найновішого: клієнтка, AI-помічник, майстер, система (`author`), голосові з тривалістю й розшифровкою,
     * статус доставки вихідних. Старші — з `cursor = meta.next_cursor`, доки він не стане `null`.
     *
     * @throws NotFoundHttpException
     */
    public function index(string $conversation, ListMessagesRequest $request, MemberDirectory $members, TenantDirectory $tenants, ConversationViews $views, DatabaseManager $db): AnonymousResourceCollection
    {
        $member = ConversationController::member($members);
        ConversationController::visibleRow($views, $db, $member, $conversation);
        $timezone = ConversationController::timezone($tenants, $member);

        $page = $views->messagePage(ConversationController::connection($db), $conversation, $request->perPage(), $request->cursor());
        $items = $views->messageViews($member, array_values($page->items()));

        $page->through(fn (stdClass $row): MessageResource => new MessageResource($items[(string) $row->id], $timezone, $row));

        return MessageResource::collection($page);
    }

    /**
     * Відповісти клієнтці.
     *
     * Майстер пише сам: повідомлення йде каналом розмови з підписом «{Ім'я} (майстер):», щоб клієнтка бачила, що
     * відповідає людина, а не AI-помічник. Розмова переходить до майстра: `ai_state = human_active`, AI на паузі 120 хв
     * (`ai_resume_at`; кожна відповідь продовжує строк), непрочитане й «чекає на відповідь» скинуто. Відповідь — 201 з
     * повідомленням у стані `pending`; доставку (`sent` чи `failed` з причиною) видно в стрічці після події realtime
     * `conversation.message`. Канал (`channel`) недоступний — 422 `channel_unavailable` з причиною `reason`, нічого не
     * надіслано. Заголовок `Idempotency-Key` обов'язковий: повтор того самого запиту поверне ту саму відповідь.
     *
     * @throws NotFoundHttpException
     * @throws ChannelUnavailable
     */
    public function store(string $conversation, SendMessageRequest $request, MemberDirectory $members, TenantDirectory $tenants, ConversationViews $views, SendStaffReply $send, DatabaseManager $db): JsonResponse
    {
        $member = ConversationController::member($members);
        ConversationController::visibleRow($views, $db, $member, $conversation);
        $connection = ConversationController::connection($db);

        try {
            $messageId = $send->handle($connection, $member->tenantId, $conversation, new StaffReply($request->text(), $request->channel(), $member->staffId, $member->userId));
        } catch (ConversationNotFound) {
            throw new NotFoundHttpException;
        } catch (ReplyChannelUnavailable $e) {
            throw new ChannelUnavailable($e);
        }

        $message = $views->message($connection, $member, $messageId) ?? throw new NotFoundHttpException;

        return (new MessageResource($message, ConversationController::timezone($tenants, $member)))->response()->setStatusCode(201);
    }
}
