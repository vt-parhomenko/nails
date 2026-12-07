<?php

namespace App\Modules\Messaging\Actions;

use App\Modules\Messaging\Events\ConversationChanged;
use App\Modules\Messaging\Support\ConversationAccess;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;

/**
 * Майстер прочитав розмову (POST /api/v1/conversations/{id}/read, задача 2.1.3): непрочитане скинуто для всієї студії
 * (лічильник розмови один, арх. 4.7). «Чекає на відповідь» не знімається: клієнтка все ще чекає, доки майстер не
 * відповість чи не поверне AI. Нове вхідне після прочитання знову сповістить майстра (RouteInboundMessage).
 */
final readonly class MarkConversationRead
{
    public function __construct(private ConversationAccess $access, private Dispatcher $events) {}

    /** @return bool чи щось змінилося */
    public function handle(Connection $db, string $tenantId, string $conversationId, ?string $clientId): bool
    {
        $changed = $db->update(
            'update conversations set unread_for_staff = 0, updated_at = now() where tenant_id = ? and id = ? and unread_for_staff > 0',
            [$tenantId, $conversationId],
        );

        if ($changed === 0) {
            return false;
        }

        $this->events->dispatch(new ConversationChanged($tenantId, $conversationId, $this->access->staffIds($tenantId, $clientId)));

        return true;
    }
}
