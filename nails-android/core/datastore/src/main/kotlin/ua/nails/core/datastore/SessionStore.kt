package ua.nails.core.datastore

import androidx.datastore.core.DataStore
import java.util.UUID
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map

/** Storage of the session token and the per-install device id. */
interface SessionStore {
    val session: Flow<StoredSession?>

    suspend fun currentSession(): StoredSession?

    /** Returns the stored device id, creating it on first use. */
    suspend fun deviceId(): String

    suspend fun save(session: StoredSession)

    /**
     * Applies [transform] only if the session still holds [token]: a profile loaded for an old sign-in must not
     * bring a signed-out session back or overwrite a newer one. Returns whether it was applied.
     */
    suspend fun updateIfToken(token: String, transform: (StoredSession) -> StoredSession): Boolean

    /** Clears the session only if it still holds [token] (a newer login must not be wiped). Returns whether it did. */
    suspend fun clearIfToken(token: String): Boolean
}

/** [SessionStore] in DataStore, encrypted with Tink AEAD ([EncryptedStateSerializer]). */
@Singleton
internal class EncryptedSessionStore @Inject constructor(
    private val dataStore: DataStore<StoredState>,
) : SessionStore {
    override val session: Flow<StoredSession?> = dataStore.data.map { it.session }.distinctUntilChanged()

    override suspend fun currentSession(): StoredSession? = dataStore.data.first().session

    override suspend fun deviceId(): String {
        dataStore.data.first().deviceId?.let { return it }
        return dataStore.updateData { state ->
            if (state.deviceId != null) state else state.copy(deviceId = UUID.randomUUID().toString())
        }.deviceId!!
    }

    override suspend fun save(session: StoredSession) {
        dataStore.updateData { it.copy(session = session) }
    }

    override suspend fun updateIfToken(token: String, transform: (StoredSession) -> StoredSession): Boolean {
        var applied = false
        dataStore.updateData { state ->
            val current = state.session
            if (current?.token == token) {
                applied = true
                state.copy(session = transform(current).copy(token = token))
            } else {
                state
            }
        }
        return applied
    }

    override suspend fun clearIfToken(token: String): Boolean {
        var cleared = false
        dataStore.updateData { state ->
            if (state.session?.token == token) {
                cleared = true
                state.copy(session = null)
            } else {
                state
            }
        }
        return cleared
    }
}
