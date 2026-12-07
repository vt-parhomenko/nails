package ua.nails.core.model

import java.time.Instant
import java.time.OffsetDateTime

/**
 * A client card as the master sees it (ClientResource, architecture 4.5, 7.20): contacts, notes, the blacklist and
 * visit counters. A studio master gets only their own clients; merged and erased clients are never returned.
 */
data class Client(
    val id: String,
    val displayName: String,
    /** E.164 or null. */
    val phone: String?,
    val notes: String?,
    /** Where the client came from first: `web` (booking page), `staff_app` (added by a master)… */
    val firstChannel: String? = null,
    val createdByStaffId: String? = null,
    val preferredStaffId: String? = null,
    /** In the blacklist: cannot book themselves in any channel (the booking page says «зв'яжіться з майстром»). */
    val isBlocked: Boolean = false,
    val blockedAt: OffsetDateTime? = null,
    val blockedReason: String? = null,
    /** `staff_id` of the master who blocked the client. */
    val blockedBy: String? = null,
    /** Appointments except cancelled and declined ones. */
    val visitsCount: Int = 0,
    val completedVisitsCount: Int = 0,
    val noShowCount: Int = 0,
    /** Start of the last completed appointment. */
    val lastVisitAt: OffsetDateTime? = null,
    val createdAt: OffsetDateTime? = null,
    /** For `If-Match` of PATCH (architecture 7.1). */
    val version: Long = 0,
) {
    fun toSummary(): ClientSummary = ClientSummary(id, displayName, phone, isBlocked, visitsCount)
}

/** POST /clients (architecture 7.20): a name as the master writes it, maybe a phone (any UA mobile form) and notes. */
data class NewClient(val displayName: String, val phone: String?, val notes: String?)

/**
 * PATCH /clients/{id}: a null field stays as it is; an empty [phone] or [notes] removes it (architecture 7.20).
 * The app sends only what the master changed, so a concurrent change of another field is not overwritten.
 */
data class ClientChanges(
    val displayName: String? = null,
    val phone: String? = null,
    val notes: String? = null,
) {
    val isEmpty: Boolean get() = displayName == null && phone == null && notes == null
}

/**
 * A merge of two clients (POST /clients/merge, POST /client-merges/{id}/revert, architecture 4.5, 7.20): [fromClient]
 * became part of [intoClient]; both cards as they are after the action.
 */
data class ClientMerge(
    val id: String,
    val fromClientId: String,
    val intoClientId: String,
    val createdAt: OffsetDateTime?,
    /** Null while the merge holds. */
    val revertedAt: OffsetDateTime?,
    val fromClient: Client,
    val intoClient: Client,
)

/**
 * A merge done on this device, kept locally so the card of [intoClientId] can offer «Роз'єднати» later: the API
 * returns the merge id only in the answer of the merge itself and has no list of merges (architecture 10.15).
 */
data class MergedClient(
    val mergeId: String,
    val intoClientId: String,
    val fromClientId: String,
    val fromName: String,
    val fromPhone: String?,
    val mergedAt: Instant,
)

/** One cursor page of a list (Laravel cursor pagination, architecture 7.1); [nextCursor] null — the last page. */
data class Page<T>(val items: List<T>, val nextCursor: String?)
