package ua.nails.core.data

import java.io.IOException
import java.security.GeneralSecurityException
import java.security.ProviderException
import java.time.ZoneId
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.map
import ua.nails.core.datastore.SessionStore
import ua.nails.core.datastore.StoredSession
import ua.nails.core.model.Session
import ua.nails.core.model.UaPhone
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.MasterNetworkDataSource

interface SessionRepository {
    /** Null while signed out. Emits after every login, logout and 401. */
    val session: Flow<Session?>

    /**
     * Exchanges phone + one-time code (SMS or `auth:login-code` from the operator) for a token.
     * [phone] may be in any form [UaPhone.normalize] accepts.
     */
    suspend fun login(phone: String, code: String): ApiResult<Session>

    /** Revokes the token on the server (best effort) and always forgets it locally. */
    suspend fun logout()
}

@Singleton
internal class DefaultSessionRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
    private val store: SessionStore,
    private val deviceInfo: DeviceInfo,
) : SessionRepository {

    override val session: Flow<Session?> = store.session.map { it?.toSession() }

    override suspend fun login(phone: String, code: String): ApiResult<Session> = try {
        doLogin(phone, code)
    } catch (e: IOException) {
        ApiResult.Failure(ApiError.Unexpected(e))
    } catch (e: GeneralSecurityException) {
        // Android Keystore / Tink failure while encrypting the session: report instead of crashing.
        ApiResult.Failure(ApiError.Unexpected(e))
    } catch (e: ProviderException) {
        ApiResult.Failure(ApiError.Unexpected(e))
    }

    private suspend fun doLogin(phone: String, code: String): ApiResult<Session> {
        val e164 = UaPhone.normalize(phone)
            ?: return ApiResult.Failure(ApiError.Unexpected(IllegalArgumentException("Not a UA phone number")))
        val issued = when (val result = network.issueToken(e164, code.trim(), store.deviceId(), deviceInfo.name)) {
            is ApiResult.Failure -> return result
            is ApiResult.Success -> result.value
        }
        val pending = StoredSession(token = issued.token, expiresAt = issued.expiresAt?.toString())
        // Save first: GET /me needs the token in the Authorization header.
        store.save(pending)
        val stored = when (val me = network.me()) {
            is ApiResult.Success -> pending.copy(
                userName = me.value.userName,
                tenantName = me.value.tenantName,
                timeZone = me.value.timeZone.id,
            )
            // The token is valid; profile details are optional for v0 and fall back to defaults.
            is ApiResult.Failure -> if (me.error is ApiError.Unauthorized) return me else pending
        }
        store.save(stored)
        return ApiResult.Success(stored.toSession())
    }

    override suspend fun logout() {
        val current = store.currentSession() ?: return
        network.logout()
        store.clearIfToken(current.token)
    }
}

internal fun StoredSession.toSession() = Session(
    userName = userName,
    tenantName = tenantName,
    timeZone = timeZone?.let { runCatching { ZoneId.of(it) }.getOrNull() } ?: Session.DEFAULT_TIME_ZONE,
)
