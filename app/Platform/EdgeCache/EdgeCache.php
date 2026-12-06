<?php

namespace App\Platform\EdgeCache;

/**
 * Кеш HTML публічних сторінок на edge Cloudflare (арх. 11.1, 11.3, 14.1): після змін даних, з яких зібрано сторінку,
 * її URL інвалідуються. Викликається лише із задачі черги PurgeEdgeCache, щоб збій Cloudflare не ламав зміну даних.
 */
interface EdgeCache
{
    /**
     * Інвалідувати URL (повні, зі схемою й хостом). Виняток — спробувати ще раз (повтори задачі).
     *
     * @param  list<string>  $urls
     */
    public function purge(array $urls): void;
}
