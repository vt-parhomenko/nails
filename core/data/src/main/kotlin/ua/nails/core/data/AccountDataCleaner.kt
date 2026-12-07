package ua.nails.core.data

import javax.inject.Inject
import ua.nails.core.data.agent.VoiceRecordings
import ua.nails.core.datastore.AgentConversationStore
import ua.nails.core.database.CalendarCacheDao
import ua.nails.core.database.ClientMergeDao
import ua.nails.core.datastore.CalendarSlotsStore
import ua.nails.core.datastore.ShareLinksStore

/**
 * Wipes everything cached for the signed-in account (architecture 10.9) on sign-out, on 401 and before a new
 * sign-in: data of one account is never shown to another. Every new local cache is cleared here too: the calendar,
 * device merges of clients, the last GET /tenant/share of «Поділитись» (plan 1.4.10), the last GET /calendar/slots of
 * the widget's strip of the day (plan 1.4.13), voice commands that are still on the device (plan 1.6.1), the assistant's
 * conversation kept for a restart (plan 1.6.2). Device settings
 * (color scheme, plan 1.4.12) are not account data and stay.
 */
internal interface AccountDataCleaner {
    suspend fun clear()
}

internal class CacheAccountDataCleaner @Inject constructor(
    private val calendar: CalendarCacheDao,
    private val clientMerges: ClientMergeDao,
    private val shareLinks: ShareLinksStore,
    private val calendarSlots: CalendarSlotsStore,
    private val voiceRecordings: VoiceRecordings,
    private val agentConversation: AgentConversationStore,
) : AccountDataCleaner {
    override suspend fun clear() {
        calendar.clear()
        clientMerges.clear()
        shareLinks.clear()
        calendarSlots.clear()
        voiceRecordings.clear()
        agentConversation.clear()
    }
}
