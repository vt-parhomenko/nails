package ua.nails.core.testing

import java.time.Instant
import java.time.OffsetDateTime
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.map
import ua.nails.core.data.ClientsRepository
import ua.nails.core.model.Appointment
import ua.nails.core.model.Client
import ua.nails.core.model.ClientChanges
import ua.nails.core.model.ClientMerge
import ua.nails.core.model.ClientSummary
import ua.nails.core.model.MergedClient
import ua.nails.core.model.NewClient
import ua.nails.core.model.Page
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult

/**
 * Clients "on the server" in memory, plus the local log of merges. [summaries] answer the appointment form's search;
 * [byId] is everything else. Lists are by name in pages of [pageSize]; a query keeps clients whose name contains it
 * (the real everyday forms are the server's job). [listFailure] fails lists, [loadFailure] the card,
 * [nextFailure] the next change once; [pending] holds the next change until completed. Every call is recorded.
 */
class FakeClientsRepository(var summaries: List<ClientSummary> = emptyList()) : ClientsRepository {
    val byId = linkedMapOf<String, Client>()
    val history = mutableMapOf<String, List<Appointment>>()
    var pageSize = ClientsRepository.PAGE_SIZE
    var listFailure: ApiError? = null
    var loadFailure: ApiError? = null
    var nextFailure: ApiError? = null
    var pending: CompletableDeferred<Unit>? = null

    val queries = mutableListOf<String>()
    val listCalls = mutableListOf<ListCall>()
    val created = mutableListOf<NewClient>()
    val updates = mutableListOf<Triple<String, Long, ClientChanges>>()
    val blocks = mutableListOf<Pair<String, String?>>()
    val unblocks = mutableListOf<String>()
    val mergeCalls = mutableListOf<Pair<String, String>>()
    val reverts = mutableListOf<String>()
    val merges = MutableStateFlow<List<MergedClient>>(emptyList())

    data class ListCall(val query: String?, val blockedOnly: Boolean, val cursor: String?)

    fun add(client: Client) {
        byId[client.id] = client
    }

    override suspend fun search(query: String, limit: Int): ApiResult<List<ClientSummary>> {
        queries += query
        return ApiResult.Success(summaries.filter { it.displayName.contains(query, ignoreCase = true) }.take(limit))
    }

    override suspend fun clients(query: String?, blockedOnly: Boolean, cursor: String?, pageSize: Int): ApiResult<Page<Client>> {
        val search = query?.trim()?.takeIf { it.length >= ClientsRepository.MIN_QUERY_LENGTH }
        listCalls += ListCall(search, blockedOnly, cursor)
        listFailure?.let { return ApiResult.Failure(it) }
        val all = byId.values
            .filter { !blockedOnly || it.isBlocked }
            .filter { search == null || it.displayName.contains(search, ignoreCase = true) || it.phone.orEmpty().contains(search) }
            .sortedWith(compareBy({ it.displayName }, { it.id }))
        if (search != null) return ApiResult.Success(Page(all.take(pageSize), null))
        val start = cursor?.toInt() ?: 0
        val end = minOf(all.size, start + this.pageSize)
        return ApiResult.Success(Page(all.subList(start, end), end.takeIf { it < all.size }?.toString()))
    }

    override suspend fun client(id: String): ApiResult<Client> {
        loadFailure?.let { return ApiResult.Failure(it) }
        return byId[id]?.let { ApiResult.Success(it) } ?: notFound()
    }

    override suspend fun create(client: NewClient): ApiResult<Client> {
        created += client
        failOrWait()?.let { return it }
        val id = "new-${created.size}"
        val result = Client(id = id, displayName = client.displayName, phone = client.phone, notes = client.notes, version = 1)
        byId[id] = result
        return ApiResult.Success(result)
    }

    override suspend fun update(id: String, version: Long, changes: ClientChanges): ApiResult<Client> {
        updates += Triple(id, version, changes)
        failOrWait()?.let { return it }
        return change(id) {
            it.copy(
                displayName = changes.displayName ?: it.displayName,
                phone = changes.phone?.let { phone -> phone.ifEmpty { null } } ?: it.phone,
                notes = changes.notes?.let { notes -> notes.ifEmpty { null } } ?: it.notes,
            )
        }
    }

    override suspend fun block(id: String, reason: String?): ApiResult<Client> {
        blocks += id to reason
        failOrWait()?.let { return it }
        return change(id) { it.copy(isBlocked = true, blockedReason = reason, blockedAt = it.blockedAt ?: OffsetDateTime.parse(BLOCKED_AT)) }
    }

    override suspend fun unblock(id: String): ApiResult<Client> {
        unblocks += id
        failOrWait()?.let { return it }
        return change(id) { it.copy(isBlocked = false, blockedReason = null, blockedAt = null, blockedBy = null) }
    }

    override suspend fun history(id: String, cursor: String?, pageSize: Int): ApiResult<Page<Appointment>> {
        loadFailure?.let { return ApiResult.Failure(it) }
        val all = history[id].orEmpty().sortedByDescending { it.startsAt.toInstant() }
        val start = cursor?.toInt() ?: 0
        val end = minOf(all.size, start + pageSize)
        return ApiResult.Success(Page(all.subList(start, end), end.takeIf { it < all.size }?.toString()))
    }

    override suspend fun merge(from: Client, intoId: String): ApiResult<ClientMerge> {
        mergeCalls += from.id to intoId
        failOrWait()?.let { return it }
        val into = byId[intoId] ?: return notFound()
        val merged = into.copy(phone = into.phone ?: from.phone, visitsCount = into.visitsCount + from.visitsCount)
        byId.remove(from.id)
        byId[intoId] = merged
        val id = "merge-${mergeCalls.size}"
        merges.value = listOf(MergedClient(id, intoId, from.id, from.displayName, from.phone, Instant.parse(MERGED_AT))) + merges.value
        return ApiResult.Success(ClientMerge(id, from.id, intoId, null, null, from, merged))
    }

    override suspend fun revertMerge(mergeId: String): ApiResult<ClientMerge> {
        reverts += mergeId
        failOrWait()?.let { return it }
        val record = merges.value.firstOrNull { it.mergeId == mergeId } ?: return notFound()
        merges.value = merges.value.filter { it.mergeId != mergeId }
        val from = Client(record.fromClientId, record.fromName, record.fromPhone, null, version = 1)
        byId[from.id] = from
        val into = byId.getValue(record.intoClientId)
        return ApiResult.Success(ClientMerge(mergeId, from.id, into.id, null, null, from, into))
    }

    override fun observeMergesInto(clientId: String): Flow<List<MergedClient>> =
        merges.map { list -> list.filter { it.intoClientId == clientId } }

    override suspend fun forgetMerge(mergeId: String) {
        merges.value = merges.value.filter { it.mergeId != mergeId }
    }

    private suspend fun failOrWait(): ApiResult.Failure? {
        pending?.let {
            pending = null
            it.await()
        }
        val failure = nextFailure ?: return null
        nextFailure = null
        return ApiResult.Failure(failure)
    }

    private fun change(id: String, update: (Client) -> Client): ApiResult<Client> {
        val current = byId[id] ?: return notFound()
        val next = update(current).copy(version = current.version + 1)
        byId[id] = next
        return ApiResult.Success(next)
    }

    private fun notFound() = ApiResult.Failure(ApiError.Http(404, null))

    private companion object {
        const val BLOCKED_AT = "2026-12-07T10:00:00+02:00"
        const val MERGED_AT = "2026-12-07T08:00:00Z"
    }
}
