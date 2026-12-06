package ua.nails.feature.auth

import java.io.IOException
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.data.SessionRepository
import ua.nails.core.model.Session
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.Problem
import ua.nails.core.testing.MainDispatcherRule

class LoginViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val sessions = FakeSessionRepository()
    private val viewModel = LoginViewModel(sessions)

    @Test
    fun inputIsSanitized() {
        viewModel.onPhoneChange("+380 (67) 123-45-67")
        viewModel.onCodeChange("12a34-5678")
        assertEquals("671234567", viewModel.state.value.phoneDigits)
        assertEquals("123456", viewModel.state.value.code)
    }

    @Test
    fun invalidInputIsReportedWithoutCallingServer() {
        viewModel.onPhoneChange("67123")
        viewModel.onCodeChange("12")
        viewModel.submit()
        val state = viewModel.state.value
        assertTrue(state.phoneInvalid)
        assertTrue(state.codeInvalid)
        assertTrue(sessions.calls.isEmpty())
    }

    @Test
    fun successfulLoginSendsE164AndStopsProgress() = runTest {
        val pending = CompletableDeferred<ApiResult<Session>>()
        sessions.next = pending
        viewModel.onPhoneChange("671234567")
        viewModel.onCodeChange("123456")

        viewModel.submit()
        assertTrue(viewModel.state.value.isSubmitting)
        viewModel.submit() // double tap is ignored
        pending.complete(ApiResult.Success(Session(null, null, Session.DEFAULT_TIME_ZONE)))

        assertEquals(listOf("+380671234567" to "123456"), sessions.calls)
        assertFalse(viewModel.state.value.isSubmitting)
        assertNull(viewModel.state.value.error)
    }

    @Test
    fun serverErrorsAreMappedToMessages() = runTest {
        viewModel.onPhoneChange("671234567")
        viewModel.onCodeChange("123456")
        val cases = listOf(
            ApiError.Http(422, Problem(422, "login_code_invalid", null, null, mapOf("code" to listOf("bad")))) to
                LoginError.InvalidCredentials,
            ApiError.Unauthorized(null) to LoginError.InvalidCredentials,
            ApiError.RateLimited(60, null) to LoginError.TooManyAttempts,
            ApiError.Network(IOException()) to LoginError.Network,
            ApiError.UpdateRequired(null) to LoginError.UpdateRequired,
            ApiError.Http(503, null) to LoginError.Server,
            ApiError.Http(404, null) to LoginError.Server,
        )
        for ((error, expected) in cases) {
            sessions.next = CompletableDeferred(ApiResult.Failure(error))
            viewModel.submit()
            assertEquals(error.toString(), expected, viewModel.state.value.error)
            assertFalse(viewModel.state.value.isSubmitting)
        }
        // The 422 case marked the code field as rejected, not as "not 6 digits" (it has 6 digits).
        sessions.next = CompletableDeferred(ApiResult.Failure(cases.first().first))
        viewModel.submit()
        assertTrue(viewModel.state.value.codeRejected)
        assertFalse(viewModel.state.value.codeInvalid)
        assertFalse(viewModel.state.value.phoneInvalid)
        // Editing the code or the phone clears the mark.
        viewModel.onCodeChange("654321")
        assertFalse(viewModel.state.value.codeRejected)
    }

    @Test
    fun correctCodeWithoutActiveMembershipIsNotReportedAsWrongCode() = runTest {
        // Server 1.1.8: the code is right, but the user has no active membership in any tenant (architecture 7.12).
        sessions.next = CompletableDeferred(
            ApiResult.Failure(ApiError.Http(403, Problem(403, "no_active_membership", "Немає доступу до жодного кабінету.", null))),
        )
        viewModel.onPhoneChange("671234567")
        viewModel.onCodeChange("123456")
        viewModel.submit()

        val state = viewModel.state.value
        assertEquals(LoginError.NoActiveMembership, state.error)
        assertFalse(state.phoneInvalid)
        assertFalse(state.codeInvalid)
    }

    @Test
    fun suspendedTenantIsToldApartFromWrongCode() = runTest {
        // Server 1.2.9: the operator suspended the tenant (`tenant:suspend`), the code itself was right.
        sessions.next = CompletableDeferred(
            ApiResult.Failure(ApiError.Http(403, Problem(403, "tenant_suspended", "Кабінет призупинено.", null))),
        )
        viewModel.onPhoneChange("671234567")
        viewModel.onCodeChange("123456")
        viewModel.submit()

        assertEquals(LoginError.Suspended, viewModel.state.value.error)
        assertFalse(viewModel.state.value.codeInvalid)
    }

    @Test
    fun forbiddenWithoutKnownCodeIsAServerProblem() = runTest {
        // E.g. an HTML 403 from Cloudflare: it says nothing about the phone or the code.
        sessions.next = CompletableDeferred(ApiResult.Failure(ApiError.Http(403, null)))
        viewModel.onPhoneChange("671234567")
        viewModel.onCodeChange("123456")
        viewModel.submit()

        assertEquals(LoginError.Server, viewModel.state.value.error)
    }

    @Test
    fun editingClearsTheError() = runTest {
        sessions.next = CompletableDeferred(ApiResult.Failure(ApiError.Unauthorized(null)))
        viewModel.onPhoneChange("671234567")
        viewModel.onCodeChange("123456")
        viewModel.submit()
        viewModel.onCodeChange("654321")
        assertNull(viewModel.state.value.error)
    }

    private class FakeSessionRepository : SessionRepository {
        val calls = mutableListOf<Pair<String, String>>()
        var next = CompletableDeferred<ApiResult<Session>>(ApiResult.Success(Session(null, null, Session.DEFAULT_TIME_ZONE)))

        override val session: Flow<Session?> = emptyFlow()

        override suspend fun login(phone: String, code: String): ApiResult<Session> {
            calls += phone to code
            return next.await()
        }

        override suspend fun refreshProfile(): ApiResult<Unit> = ApiResult.Success(Unit)

        override suspend fun logout() = Unit
    }
}
