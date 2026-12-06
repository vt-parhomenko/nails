package ua.nails.core.datastore

import androidx.datastore.core.CorruptionException
import androidx.datastore.core.Serializer
import com.google.crypto.tink.Aead
import java.io.InputStream
import java.io.OutputStream
import java.security.GeneralSecurityException
import kotlinx.serialization.SerializationException
import kotlinx.serialization.json.Json

/**
 * Whole DataStore file = Tink AEAD ciphertext of the JSON state. [aeadProvider] is called lazily on the
 * DataStore IO thread because creating the Android Keystore backed primitive is slow.
 */
internal class EncryptedStateSerializer(
    aeadProvider: () -> Aead,
) : Serializer<StoredState> {

    private val aead by lazy(aeadProvider)

    override val defaultValue: StoredState = StoredState()

    override suspend fun readFrom(input: InputStream): StoredState {
        val bytes = input.readBytes()
        if (bytes.isEmpty()) return defaultValue
        return try {
            val plain = aead.decrypt(bytes, ASSOCIATED_DATA)
            json.decodeFromString(StoredState.serializer(), plain.decodeToString())
        } catch (e: GeneralSecurityException) {
            // Key lost (reinstall, restored backup, Keystore reset): start from a clean state.
            throw CorruptionException("Cannot decrypt session state", e)
        } catch (e: SerializationException) {
            throw CorruptionException("Cannot parse session state", e)
        }
    }

    override suspend fun writeTo(t: StoredState, output: OutputStream) {
        val plain = json.encodeToString(StoredState.serializer(), t).encodeToByteArray()
        output.write(aead.encrypt(plain, ASSOCIATED_DATA))
    }

    private companion object {
        val ASSOCIATED_DATA = "nails.session.v1".encodeToByteArray()
        val json = Json { ignoreUnknownKeys = true }
    }
}
