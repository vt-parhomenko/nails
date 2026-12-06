package ua.nails.core.data

import app.cash.turbine.test
import java.io.IOException
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.launch
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.core.datastore.SessionStore
import ua.nails.core.datastore.StoredSession
import ua.nails.core.datastore.StoredStaff
import ua.nails.core.model.Appointment
import ua.nails.core.model.Calendar
import ua.nails.core.model.Me
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Session
import ua.nails.core.model.StaffMember
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.IssuedToken
import ua.nails.core.network.MasterNetworkDataSource

class DefaultSessionRepositoryTest {
    private val network = FakeNetwork()
    private val store = FakeSessionStore()
    private val cleaner = FakeCleaner()
    private val repository = DefaultSessionRepository(network, store, DeviceInfo("Google Pixel 8"), cleaner)

    @Test
    fun loginNormalizesPhoneSavesTokenAndProfile() = runTest {
        network.meResult = ApiResult.Success(me(timeZone = "Europe/Warsaw"))

        val result = repository.login("067 123 45 67", " 123456 ")

        assertEquals(TokenCall("+380671234567", "123456", "device-1", "Google Pixel 8"), network.tokenCalls.single())
        assertEquals("GET /me must see the new token", "1|abc", network.tokenSeenByMe)
        val session = (result as ApiResult.Success).value
        assertEquals("Олена", session.userName)
        assertEquals("Студія", session.tenantName)
        assertEquals(ZoneId.of("Europe/Warsaw"), session.timeZone)
        assertEquals("+380671234567", session.userPhone)
        assertEquals(
            TenantUi(TenantMode.Studio, MembershipRole.Owner, "s1", listOf(StaffMember("s1", "Олена"), StaffMember("s2", "Ірина"))),
            session.tenantUi,
        )
        assertEquals(
            StoredSession(
                token = "1|abc",
                expiresAt = "2027-03-06T12:00+02:00",
                userName = "Олена",
                tenantName = "Студія",
                timeZone = "Europe/Warsaw",
                userPhone = "+380671234567",
                tenantMode = "studio",
                role = "owner",
                staffId = "s1",
                staff = listOf(StoredStaff("s1", "Олена"), StoredStaff("s2", "Ірина")),
            ),
            store.state.value,
        )
        assertEquals("the previous account's cache is wiped", 1, cleaner.clears)
    }

    @Test
    fun signInFinishesAfterTheCallerIsCancelledOnceTheTokenIsSaved() = runTest {
        // On a device: saving the token switches the app to the tabs and clears the sign-in screen's ViewModel,
        // which cancelled GET /me, so the profile (role, tenant, masters) stayed empty until a restart.
        val profile = CompletableDeferred<Unit>()
        network.meGate = profile
        val login = launch { repository.login("0671234567", "123456") }
        store.state.first { it != null }

        login.cancel()
        profile.complete(Unit)
        login.join()

        assertEquals(1, network.meCalls)
        assertEquals("Студія", store.state.value?.tenantName)
        assertEquals("owner", store.state.value?.role)
    }

    @Test
    fun sessionKeyChangesWithTheTokenAndHidesIt() = runTest {
        val first = (repository.login("0671234567", "123456") as ApiResult.Success).value
        network.tokenResult = ApiResult.Success(IssuedToken("2|xyz", null))
        val second = (repository.login("0671234567", "123456") as ApiResult.Success).value

        assertEquals(16, first.key.length)
        assertNotEquals(first.key, second.key)
        assertTrue(!first.key.contains("abc"))
    }

    @Test
    fun failedTokenRequestSavesNothing() = runTest {
        network.tokenResult = ApiResult.Failure(ApiError.Network(IOException("offline")))

        val result = repository.login("0671234567", "123456")

        assertTrue((result as ApiResult.Failure).error is ApiError.Network)
        assertNull(store.state.value)
        assertEquals(0, cleaner.clears)
    }

    @Test
    fun profileFailureStillSignsInWithDefaults() = runTest {
        network.meResult = ApiResult.Failure(ApiError.Http(500, null))

        val session = (repository.login("0671234567", "123456") as ApiResult.Success).value

        assertNull(session.userName)
        assertEquals(Session.DEFAULT_TIME_ZONE, session.timeZone)
        assertEquals("no owner-only controls before GET /me", TenantUi(role = MembershipRole.Master), session.tenantUi)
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
    fun refreshProfileUpdatesModeAndMastersOfTheSameSignIn() = runTest {
        store.state.value = StoredSession(token = "1|abc", tenantMode = "solo", role = "owner")
        network.meResult = ApiResult.Success(me("Europe/Kyiv"))

        assertEquals(ApiResult.Success(Unit), repository.refreshProfile())

        val session = repository.session.first()!!
        assertTrue(session.tenantUi.showsStudioControls)
        assertEquals("1|abc", store.state.value?.token)
    }

    @Test
    fun refreshProfileAfterLogoutDoesNothing() = runTest {
        assertEquals(ApiResult.Success(Unit), repository.refreshProfile())
        assertEquals(0, network.meCalls)
        assertNull(store.state.value)
    }

    @Test
    fun logoutClearsSessionAndCacheEvenWhenServerIsUnreachable() = runTest {
        store.state.value = StoredSession(token = "1|abc", timeZone = "Europe/Kyiv")
        network.logoutResult = ApiResult.Failure(ApiError.Network(IOException("offline")))

        repository.session.test {
            assertEquals(ZoneId.of("Europe/Kyiv"), awaitItem()?.timeZone)
            repository.logout()
            assertNull(awaitItem())
        }
        assertEquals(1, network.logoutCalls)
        assertEquals(1, cleaner.clears)
    }

    private fun me(timeZone: String) = Me(
        userId = "u1",
        userName = "Олена",
        tenantId = "t1",
        tenantName = "Студія",
        tenantMode = TenantMode.Studio,
        timeZone = ZoneId.of(timeZone),
        role = MembershipRole.Owner,
        staff = listOf(StaffMember("s1", "Олена"), StaffMember("s2", "Ірина")),
        userPhone = "+380671234567",
        staffId = "s1",
    )

    private data class TokenCall(val phone: String, val code: String, val deviceId: String, val deviceName: String)

    private class FakeCleaner : AccountDataCleaner {
        var clears = 0
        override suspend fun clear() {
            clears++
        }
    }

    private inner class FakeNetwork : MasterNetworkDataSource {
        val tokenCalls = mutableListOf<TokenCall>()
        var tokenResult: ApiResult<IssuedToken> =
            ApiResult.Success(IssuedToken("1|abc", OffsetDateTime.parse("2027-03-06T12:00:00+02:00")))
        var meResult: ApiResult<Me> = ApiResult.Success(me("Europe/Kyiv"))
        var tokenSeenByMe: String? = null
        var meCalls = 0
        var logoutResult: ApiResult<Unit> = ApiResult.Success(Unit)
        var logoutCalls = 0

        override suspend fun issueToken(phone: String, code: String, deviceId: String, deviceName: String) =
            tokenResult.also { tokenCalls += TokenCall(phone, code, deviceId, deviceName) }

        override suspend fun logout(): ApiResult<Unit> = logoutResult.also { logoutCalls++ }

        /** When set, GET /me answers only after it completes. */
        var meGate: CompletableDeferred<Unit>? = null

        override suspend fun me(): ApiResult<Me> {
            meCalls++
            tokenSeenByMe = store.state.value?.token
            meGate?.await()
            return meResult
        }

        override suspend fun appointments(from: LocalDate, to: LocalDate): ApiResult<List<Appointment>> =
            error("not used")

        override suspend fun calendar(from: LocalDate, to: LocalDate): ApiResult<Calendar> = error("not used")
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

        override suspend fun updateIfToken(token: String, transform: (StoredSession) -> StoredSession): Boolean {
            val current = state.value?.takeIf { it.token == token } ?: return false
            state.value = transform(current)
            return true
        }

        override suspend fun clearIfToken(token: String): Boolean {
            if (state.value?.token != token) return false
            state.value = null
            return true
        }
    }
}
