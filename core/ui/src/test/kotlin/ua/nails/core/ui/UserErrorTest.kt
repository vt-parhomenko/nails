package ua.nails.core.ui

import java.io.IOException
import org.junit.Assert.assertEquals
import org.junit.Test
import ua.nails.core.network.ApiError
import ua.nails.core.network.Problem
import ua.nails.core.network.ProblemCode
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

class UserErrorTest {
    private fun http(status: Int, code: String? = null) = ApiError.Http(status, code?.let { Problem(status, it, null, null) })

    @Test
    fun everyApiErrorHasAMessage() {
        val cases = mapOf(
            ApiError.Network(IOException()) to UserError.Network,
            ApiError.UpdateRequired(null) to UserError.UpdateRequired,
            ApiError.RateLimited(30, null) to UserError.TooManyRequests,
            ApiError.Unauthorized(null) to UserError.SignedOut,
            ApiError.Unexpected(IllegalStateException()) to UserError.Server,
            http(412, ProblemCode.VERSION_MISMATCH) to UserError.Stale,
            http(412) to UserError.Stale,
            http(403, ProblemCode.FORBIDDEN) to UserError.Forbidden,
            http(403, ProblemCode.TENANT_SUSPENDED) to UserError.Suspended,
            http(404) to UserError.NotFound,
            http(428, ProblemCode.PRECONDITION_REQUIRED) to UserError.Server,
            http(500, ProblemCode.SERVER_ERROR) to UserError.Server,
            http(502) to UserError.Server,
        )
        cases.forEach { (error, expected) -> assertEquals(error.toString(), expected, error.toUserError()) }
    }
}
