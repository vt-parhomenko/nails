package ua.nails.core.data

import java.time.ZoneId
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.async
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import ua.nails.core.datastore.ShareLinksStore
import ua.nails.core.datastore.StoredShareLinks
import ua.nails.core.model.InstagramShare
import ua.nails.core.model.Session
import ua.nails.core.model.TelegramShare
import ua.nails.core.model.TenantShare
import ua.nails.core.model.ViberShare
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult

class ShareRepositoryTest {
    private val share = TenantShare(
        bookingUrl = "https://example.ua/demo/book?src=link",
        qrUrl = "https://example.ua/demo/book?src=qr",
        instagramBioUrl = "https://example.ua/demo/book?src=ig",
        landingUrl = "https://example.ua/demo",
        qrCaption = "Онлайн-запис · Демо",
        telegram = TelegramShare("https://t.me/demo_bot?startapp", "demo_bot", hasMainWebApp = true, status = "active"),
        instagram = InstagramShare("https://instagram.com/demo.nails", "demo.nails"),
        viber = ViberShare("viber://chat?number=%2B380671234567"),
    )
    private val store = InMemoryShareLinksStore()
    private val sessions = Sessions(session("k1"))
    private val network = ShareNetwork()
    private val repository = CachedShareRepository(network, store, sessions)

    @Test
    fun loadedLinksAreKeptForTheOfflineSheetAndQr() = runTest {
        assertNull("nothing loaded yet", repository.share.first())

        network.answer = CompletableDeferred(ApiResult.Success(share))
        assertEquals(ApiResult.Success(share), repository.refresh())
        assertEquals(share, repository.share.first())

        // Offline: the request fails, the stored links stay.
        network.answer = CompletableDeferred(ApiResult.Failure(ApiError.Network(java.io.IOException("offline"))))
        repository.refresh()
        assertEquals(share, repository.share.first())
    }

    @Test
    fun linksWithoutContactsAndBotRoundTrip() = runTest {
        val bare = share.copy(telegram = null, instagram = null, viber = null)
        network.answer = CompletableDeferred(ApiResult.Success(bare))
        repository.refresh()
        assertEquals(bare, repository.share.first())
    }

    @Test
    fun anotherSignInNeverSeesTheLinksOfThePreviousOne() = runTest {
        network.answer = CompletableDeferred(ApiResult.Success(share))
        repository.refresh()

        sessions.state.value = session("k2")
        assertNull(repository.share.first())
        sessions.state.value = null
        assertNull(repository.share.first())
    }

    @Test
    fun anAnswerArrivingAfterSignOutIsNotStored() = runTest {
        network.answer = CompletableDeferred()
        val call = async { repository.refresh() }
        testScheduler.runCurrent()
        sessions.state.value = session("k2")
        network.answer.complete(ApiResult.Success(share))
        call.await()

        assertNull(store.links.first())
    }

    private fun session(key: String) = Session(userName = "Олена", tenantName = "Демо", timeZone = ZoneId.of("Europe/Kyiv"), key = key)

    private class ShareNetwork : UnusedNetwork() {
        var answer = CompletableDeferred<ApiResult<TenantShare>>()

        override suspend fun tenantShare(): ApiResult<TenantShare> = answer.await()
    }

    private class Sessions(initial: Session?) : SessionRepository {
        val state = MutableStateFlow(initial)
        override val session: Flow<Session?> = state

        override suspend fun login(phone: String, code: String): ApiResult<Session> = error("not used")

        override suspend fun refreshProfile(): ApiResult<Unit> = error("not used")

        override suspend fun logout() = error("not used")
    }
}

/** [ShareLinksStore] in memory. */
internal class InMemoryShareLinksStore : ShareLinksStore {
    private val state = MutableStateFlow<StoredShareLinks?>(null)
    override val links: Flow<StoredShareLinks?> = state

    override suspend fun save(links: StoredShareLinks) {
        state.value = links
    }

    override suspend fun clear() {
        state.value = null
    }
}
