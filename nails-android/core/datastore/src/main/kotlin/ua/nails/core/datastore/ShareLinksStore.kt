package ua.nails.core.datastore

import androidx.datastore.core.DataStore
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.map
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/**
 * The last answer of GET /tenant/share (architecture 10.10): «Поділитись» and the QR code work without the
 * network. Public links only, so plain JSON. [owner] is the `Session.key` of the sign-in that loaded it: links of
 * one account are never shown to another, even if a late answer is written after sign-out. New fields must have
 * defaults: older files are read with them missing.
 */
@Serializable
data class StoredShareLinks(
    val owner: String,
    @SerialName("booking_url") val bookingUrl: String,
    @SerialName("qr_url") val qrUrl: String,
    @SerialName("instagram_bio_url") val instagramBioUrl: String,
    @SerialName("landing_url") val landingUrl: String,
    @SerialName("qr_caption") val qrCaption: String,
    val telegram: StoredTelegramLink? = null,
    @SerialName("instagram_url") val instagramUrl: String? = null,
    @SerialName("instagram_username") val instagramUsername: String? = null,
    @SerialName("viber_url") val viberUrl: String? = null,
)

@Serializable
data class StoredTelegramLink(
    val url: String,
    val username: String,
    @SerialName("has_main_web_app") val hasMainWebApp: Boolean = false,
    val status: String = "active",
)

@Serializable
internal data class StoredShareState(val links: StoredShareLinks? = null)

interface ShareLinksStore {
    val links: Flow<StoredShareLinks?>

    suspend fun save(links: StoredShareLinks)

    suspend fun clear()
}

@Singleton
internal class DataStoreShareLinksStore @Inject constructor(
    private val dataStore: DataStore<StoredShareState>,
) : ShareLinksStore {
    override val links: Flow<StoredShareLinks?> = dataStore.data.map { it.links }.distinctUntilChanged()

    override suspend fun save(links: StoredShareLinks) {
        dataStore.updateData { StoredShareState(links) }
    }

    override suspend fun clear() {
        dataStore.updateData { StoredShareState() }
    }
}
