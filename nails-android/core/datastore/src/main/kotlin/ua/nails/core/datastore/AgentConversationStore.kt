package ua.nails.core.datastore

import androidx.datastore.core.DataStore
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.flow.first
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/**
 * The commands of the assistant's conversation (plan 1.6.2), so that a turn running when Android closed the app in the
 * background still shows its result: only what is needed to ask the server again — ids, what the master typed, where a
 * recording lies that could not be sent. Plain JSON in the app's own files (not in backups, architecture 10.9), with
 * [StoredAgentConversation.owner] = `Session.key` of the sign-in; cleared with the account's data. New fields must have
 * defaults: older files are read with them missing.
 */
@Serializable
data class StoredAgentConversation(
    val owner: String? = null,
    val exchanges: List<StoredAgentExchange> = emptyList(),
)

@Serializable
data class StoredAgentExchange(
    @SerialName("client_turn_id") val clientTurnId: String,
    @SerialName("created_at") val createdAt: String,
    val input: String,
    @SerialName("turn_id") val turnId: String? = null,
    val text: String? = null,
    @SerialName("audio_path") val audioPath: String? = null,
    @SerialName("audio_duration_ms") val audioDurationMs: Long? = null,
    @SerialName("corrects_turn_id") val correctsTurnId: String? = null,
    val screen: String? = null,
    val date: String? = null,
    @SerialName("appointment_id") val appointmentId: String? = null,
    @SerialName("client_id") val clientId: String? = null,
    @SerialName("staff_id") val staffId: String? = null,
)

interface AgentConversationStore {
    suspend fun read(): StoredAgentConversation

    suspend fun save(conversation: StoredAgentConversation)

    suspend fun clear()
}

@Singleton
internal class DataStoreAgentConversationStore @Inject constructor(
    private val dataStore: DataStore<StoredAgentConversation>,
) : AgentConversationStore {
    override suspend fun read(): StoredAgentConversation = dataStore.data.first()

    override suspend fun save(conversation: StoredAgentConversation) {
        dataStore.updateData { conversation }
    }

    override suspend fun clear() {
        dataStore.updateData { StoredAgentConversation() }
    }
}
