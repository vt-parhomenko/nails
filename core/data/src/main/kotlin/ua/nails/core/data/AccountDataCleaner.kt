package ua.nails.core.data

import javax.inject.Inject
import ua.nails.core.database.CalendarCacheDao
import ua.nails.core.database.ClientMergeDao

/**
 * Wipes everything cached for the signed-in account (architecture 10.9) on sign-out, on 401 and before a new
 * sign-in: data of one account is never shown to another. Every new local cache (e.g. the last
 * GET /tenant/share for "Поділитись", plan task 1.4.10) is cleared here too.
 */
internal interface AccountDataCleaner {
    suspend fun clear()
}

internal class CacheAccountDataCleaner @Inject constructor(
    private val calendar: CalendarCacheDao,
    private val clientMerges: ClientMergeDao,
) : AccountDataCleaner {
    override suspend fun clear() {
        calendar.clear()
        clientMerges.clear()
    }
}
