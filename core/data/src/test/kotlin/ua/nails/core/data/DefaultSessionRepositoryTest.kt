package ua.nails.core.data

import app.cash.turbine.test
import java.io.IOException
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.core.datastore.SessionStore
import ua.nails.core.datastore.StoredSession
import ua.nails.core.model.Appointment
import ua.nails.core.model.Me
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Session
import ua.nails.core.model.TenantMode
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.IssuedToken
import ua.nails.core.network.MasterNetworkDataSource

class DefaultSessionRepositoryTest {
    private val network = FakeNetwork()
    private val store = FakeSessionStore()
    private val repository = DefaultSessionRepository(network, store, DeviceInfo("Google Pixel 8"))

    @Test
    fun loginNormalizesPhoneSavesTokenAndProfile() = runTest {
        network.meResult = ApiResult.Success(me(timeZone = "Europe/Warsaw"))

        val result = repository.login("067 123 45 67", " 123456 ")

        assertEquals(TokenCall("+380671234567", "123456", "device-1", "Google Pixel 8"), network.tokenCalls.single())
        assertEquals("GET /me must see the new token", "1|abc", network.tokenSeenByMe)
        val session = (result as ApiResult.Success).value
        assertEquals(Session("Олена", "Студія", ZoneId.of("Europe/Warsaw")), session)
        assertEquals(
            StoredSession("1|abc", "2027-03-06T12:00+02:00", "Олена", "Студія", "Europe/Warsaw"),
            store.state.value,
        )
    }

    @Test
    fun failedTokenRequestSavesNothing() = runTest {
        network.tokenResult = ApiResult.Failure(ApiError.Network(IOException("offline")))

        val result = repository.login("0671234567", "123456")

        assertTrue((result as ApiResult.Failure).error is ApiError.Network)
        assertNull(store.state.value)
    }

    @Test
    fun profileFailureStillSignsInWithDefaults() = runTest {
        network.meResult = ApiResult.Failure(ApiError.Http(500, null))

        val session = (repository.login("0671234567", "123456") as ApiResult.Success).value

        assertEquals(Session(null, null, Session.DEFAULT_TIME_ZONE), session)
        assertEquals("1|abc", store.state.value?.token)
    }

    @Test
    fun profileUnauthorizedFailsLogin() = runTest {
        network.meResult = ApiResult.Failure(ApiError.Unauthorized(null))

        assertTrue((repository.login("0671234567", "123456") as ApiResult.Failure).error is ApiError.Unauthorized)
    }

    @Test
    fun storageFailureIsReportedNotThrown() = runTest {
        store.failOnSave = java.security.GeneralSecurityException("keystore unavailable")

        assertTrue((repository.login("0671234567", "123456") as ApiResult.Failure).error is ApiError.Unexpected)
    }

    @Test
    fun invalidPhoneDoesNotCallServer() = runTest {
        assertTrue(repository.login("12345", "123456") is ApiResult.Failure)
        assertTrue(network.tokenCalls.isEmpty())
    }

    @Test
    fun logoutClearsSessionEvenWhenServerIsUnreachable() = runTest {
        store.state.value = StoredSession(token = "1|abc", timeZone = "Europe/Kyiv")
        network.logoutResult = ApiResult.Failure(ApiError.Network(IOException("offline")))

        repository.session.test {
            assertEquals(Session(null, null, ZoneId.of("Europe/Kyiv")), awaitItem())
            repository.logout()
            assertNull(awaitItem())
        }
        assertEquals(1, network.logoutCalls)
    }

    private fun me(timeZone: String) = Me(
        userId = "u1",
        userName = "Олена",
        tenantId = "t1",
        tenantName = "Студія",
        tenantMode = TenantMode.Solo,
        timeZone = ZoneId.of(timeZone),
        role = MembershipRole.Owner,
        staff = emptyList(),
    )

    private data class TokenCall(val phone: String, val code: String, val deviceId: String, val deviceName: String)

    private inner class FakeNetwork : MasterNetworkDataSource {
        val tokenCalls = mutableListOf<TokenCall>()
        var tokenResult: ApiResult<IssuedToken> =
            ApiResult.Success(IssuedToken("1|abc", OffsetDateTime.parse("2027-03-06T12:00:00+02:00")))
        var meResult: ApiResult<Me> = ApiResult.Success(me("Europe/Kyiv"))
        var tokenSeenByMe: String? = null
        var logoutResult: ApiResult<Unit> = ApiResult.Success(Unit)
        var logoutCalls = 0

        override suspend fun issueToken(phone: String, code: String, deviceId: String, deviceName: String) =
            tokenResult.also { tokenCalls += TokenCall(phone, code, deviceId, deviceName) }

        override suspend fun logout(): ApiResult<Unit> = logoutResult.also { logoutCalls++ }

        override suspend fun me(): ApiResult<Me> = meResult.also { tokenSeenByMe = store.state.value?.token }

        override suspend fun appointments(from: LocalDate, to: LocalDate): ApiResult<List<Appointment>> =
            error("not used")
    }

    private class FakeSessionStore : SessionStore {
        val state = MutableStateFlow<StoredSession?>(null)
        var failOnSave: Exception? = null
        override val session: Flow<StoredSession?> = state.map { it }
        override suspend fun currentSession(): StoredSession? = state.value
        override suspend fun deviceId(): String = "device-1"
        override suspend fun save(session: StoredSession) {
            failOnSave?.let { throw it }
            state.value = session
        }

        override suspend fun clearIfToken(token: String) {
            if (state.value?.token == token) state.value = null
        }
    }
}
