package ua.nails.core.data

import javax.inject.Inject
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.first
import ua.nails.core.datastore.ShareLinksStore
import ua.nails.core.datastore.StoredShareLinks
import ua.nails.core.datastore.StoredTelegramLink
import ua.nails.core.model.InstagramShare
import ua.nails.core.model.TelegramShare
import ua.nails.core.model.TenantShare
import ua.nails.core.model.ViberShare
import ua.nails.core.network.ApiResult
import ua.nails.core.network.MasterNetworkDataSource

/**
 * Links for «Поділитись» (architecture 10.10, plan 1.4.10): the last answer of GET /tenant/share is kept in
 * DataStore, so the sheet and the QR code open without the network. Cleared with the account's data
 * ([AccountDataCleaner]); besides, a stored answer is shown only to the sign-in that loaded it.
 */
interface ShareRepository {
    /** The last loaded links of the current sign-in; null — never loaded (or signed out). */
    val share: Flow<TenantShare?>

    /** GET /tenant/share; on success the answer replaces the stored one. A failure leaves the stored one as it was. */
    suspend fun refresh(): ApiResult<TenantShare>
}

internal class CachedShareRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
    private val store: ShareLinksStore,
    private val sessions: SessionRepository,
) : ShareRepository {
    override val share: Flow<TenantShare?> = combine(store.links, sessions.session) { links, session ->
        links?.takeIf { session != null && it.owner == session.key }?.toModel()
    }.distinctUntilChanged()

    override suspend fun refresh(): ApiResult<TenantShare> {
        val owner = sessions.session.first()?.key
        val result = network.tenantShare()
        // A late answer after sign-out or another sign-in is not stored for the wrong account.
        if (result is ApiResult.Success && owner != null && sessions.session.first()?.key == owner) {
            store.save(result.value.toStored(owner))
        }
        return result
    }
}

private fun TenantShare.toStored(owner: String) = StoredShareLinks(
    owner = owner,
    bookingUrl = bookingUrl,
    qrUrl = qrUrl,
    instagramBioUrl = instagramBioUrl,
    landingUrl = landingUrl,
    qrCaption = qrCaption,
    telegram = telegram?.let { StoredTelegramLink(it.url, it.username, it.hasMainWebApp, it.status) },
    instagramUrl = instagram?.url,
    instagramUsername = instagram?.username,
    viberUrl = viber?.url,
)

private fun StoredShareLinks.toModel(): TenantShare {
    val instagramUrl = instagramUrl
    val instagramUsername = instagramUsername
    return TenantShare(
        bookingUrl = bookingUrl,
        qrUrl = qrUrl,
        instagramBioUrl = instagramBioUrl,
        landingUrl = landingUrl,
        qrCaption = qrCaption,
        telegram = telegram?.let { TelegramShare(it.url, it.username, it.hasMainWebApp, it.status) },
        instagram = if (instagramUrl != null && instagramUsername != null) InstagramShare(instagramUrl, instagramUsername) else null,
        viber = viberUrl?.let(::ViberShare),
    )
}
