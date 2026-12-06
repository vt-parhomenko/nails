package ua.nails.core.data

import java.time.Clock
import java.time.Instant
import javax.inject.Inject
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.map
import ua.nails.core.database.ClientMergeDao
import ua.nails.core.database.ClientMergeEntity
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
import ua.nails.core.network.MasterNetworkDataSource

/**
 * Clients (architecture 7.20, 10.4): online, like every screen except the day and the week (10.7). The only local
 * part is the log of merges done on this device ([observeMergesInto]): the API returns the merge id only with the
 * merge itself, and «Роз'єднати» needs it later (architecture 10.15).
 */
interface ClientsRepository {
    /** Best matches of [query] for the appointment form: "Лєна" finds Олена, digits find phones. */
    suspend fun search(query: String, limit: Int = DEFAULT_SEARCH_LIMIT): ApiResult<List<ClientSummary>>

    /**
     * A page of the list: without [query] by name, the next one by [cursor]; with [query] (at least
     * [MIN_QUERY_LENGTH] characters) only the best matches, without a next page. [blockedOnly] — the blacklist.
     */
    suspend fun clients(query: String?, blockedOnly: Boolean, cursor: String?, pageSize: Int = PAGE_SIZE): ApiResult<Page<Client>>

    suspend fun client(id: String): ApiResult<Client>

    suspend fun create(client: NewClient): ApiResult<Client>

    /** [version] — of the shown card (`If-Match`): 412 when someone changed the client meanwhile. */
    suspend fun update(id: String, version: Long, changes: ClientChanges): ApiResult<Client>

    /** Owner only; a repeat only changes the reason. */
    suspend fun block(id: String, reason: String?): ApiResult<Client>

    suspend fun unblock(id: String): ApiResult<Client>

    /** Appointments of the client, newest first. */
    suspend fun history(id: String, cursor: String?, pageSize: Int = HISTORY_PAGE_SIZE): ApiResult<Page<Appointment>>

    /** [from] becomes part of the client [intoId] (owner only); the merge is remembered for «Роз'єднати». */
    suspend fun merge(from: Client, intoId: String): ApiResult<ClientMerge>

    /** Undoes the merge; the local record goes when it is undone or the server does not know it (404). */
    suspend fun revertMerge(mergeId: String): ApiResult<ClientMerge>

    /** Merges into [clientId] done on this device that were not undone from it, newest first. */
    fun observeMergesInto(clientId: String): Flow<List<MergedClient>>

    /** Drops the local record only (the master no longer wants «Роз'єднати» for it); the server is not asked. */
    suspend fun forgetMerge(mergeId: String)

    companion object {
        const val DEFAULT_SEARCH_LIMIT = 10
        const val PAGE_SIZE = 50
        const val HISTORY_PAGE_SIZE = 20

        /** Shorter queries show the whole list: one letter matches almost everyone. */
        const val MIN_QUERY_LENGTH = 2
    }
}

internal class DefaultClientsRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
    private val merges: ClientMergeDao,
    private val clock: Clock,
) : ClientsRepository {
    override suspend fun search(query: String, limit: Int): ApiResult<List<ClientSummary>> = network.searchClients(query, limit)

    override suspend fun clients(query: String?, blockedOnly: Boolean, cursor: String?, pageSize: Int): ApiResult<Page<Client>> {
        val search = query?.trim()?.takeIf { it.length >= ClientsRepository.MIN_QUERY_LENGTH }
        return network.clients(search, blockedOnly, cursor, pageSize)
    }

    override suspend fun client(id: String): ApiResult<Client> = network.client(id)

    override suspend fun create(client: NewClient): ApiResult<Client> = network.createClient(client)

    override suspend fun update(id: String, version: Long, changes: ClientChanges): ApiResult<Client> =
        network.updateClient(id, version, changes)

    override suspend fun block(id: String, reason: String?): ApiResult<Client> = network.blockClient(id, reason)

    override suspend fun unblock(id: String): ApiResult<Client> = network.unblockClient(id)

    override suspend fun history(id: String, cursor: String?, pageSize: Int): ApiResult<Page<Appointment>> =
        network.clientHistory(id, cursor, pageSize)

    override suspend fun merge(from: Client, intoId: String): ApiResult<ClientMerge> {
        val result = network.mergeClients(from.id, intoId)
        if (result is ApiResult.Success) {
            val merge = result.value
            merges.insert(
                ClientMergeEntity(
                    mergeId = merge.id,
                    intoClientId = merge.intoClientId,
                    fromClientId = merge.fromClientId,
                    fromName = merge.fromClient.displayName.ifBlank { from.displayName },
                    fromPhone = merge.fromClient.phone ?: from.phone,
                    mergedAt = (merge.createdAt?.toInstant() ?: clock.instant()).toEpochMilli(),
                ),
            )
        }
        return result
    }

    override suspend fun revertMerge(mergeId: String): ApiResult<ClientMerge> {
        val result = network.revertClientMerge(mergeId)
        val gone = result is ApiResult.Failure && (result.error as? ApiError.Http)?.status == HTTP_NOT_FOUND
        if (result is ApiResult.Success || gone) merges.delete(mergeId)
        return result
    }

    override fun observeMergesInto(clientId: String): Flow<List<MergedClient>> = merges.observeInto(clientId).map { rows ->
        rows.map {
            MergedClient(
                mergeId = it.mergeId,
                intoClientId = it.intoClientId,
                fromClientId = it.fromClientId,
                fromName = it.fromName,
                fromPhone = it.fromPhone,
                mergedAt = Instant.ofEpochMilli(it.mergedAt),
            )
        }
    }

    override suspend fun forgetMerge(mergeId: String) = merges.delete(mergeId)

    private companion object {
        const val HTTP_NOT_FOUND = 404
    }
}
