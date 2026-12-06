package ua.nails.core.data

import java.io.IOException
import java.security.GeneralSecurityException
import java.security.MessageDigest
import java.security.ProviderException
import java.time.ZoneId
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.withContext
import ua.nails.core.datastore.SessionStore
import ua.nails.core.datastore.StoredSession
import ua.nails.core.datastore.StoredStaff
import ua.nails.core.model.Me
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Session
import ua.nails.core.model.StaffMember
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.model.UaPhone
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.IssuedToken
import ua.nails.core.network.MasterNetworkDataSource

interface SessionRepository {
    /** Null while signed out. Emits after every login, logout, 401 and profile refresh. */
    val session: Flow<Session?>

    /**
     * Exchanges phone + one-time code (SMS or `auth:login-code` from the operator) for a token.
     * [phone] may be in any form [UaPhone.normalize] accepts.
     */
    suspend fun login(phone: String, code: String): ApiResult<Session>

    /**
     * Re-reads GET /me and updates the stored profile: the owner may switch to studio, masters may be added
     * (architecture 10.8). Does nothing while signed out.
     */
    suspend fun refreshProfile(): ApiResult<Unit>

    /** Revokes the token on the server (best effort), always forgets it and the account's cache locally. */
    suspend fun logout()
}

@Singleton
internal class DefaultSessionRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
    private val store: SessionStore,
    private val deviceInfo: DeviceInfo,
    private val accountData: AccountDataCleaner,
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
        // Saving the token switches the app to the tabs, which clears the sign-in screen's ViewModel and cancels
        // its coroutine (seen on a device: GET /me was cancelled, "Ще" showed "Майстер · Мій кабінет" until a
        // restart). The rest of the sign-in must not depend on the screen that started it.
        return withContext(NonCancellable) { finishLogin(issued) }
    }

    private suspend fun finishLogin(issued: IssuedToken): ApiResult<Session> {
        // Whatever was cached belongs to the previous account.
        accountData.clear()
        val pending = StoredSession(token = issued.token, expiresAt = issued.expiresAt?.toString())
        // Save first: GET /me needs the token in the Authorization header.
        store.save(pending)
        val stored = when (val me = network.me()) {
            is ApiResult.Success -> pending.withProfile(me.value)
            // The token is valid; profile details are optional and fall back to defaults until the next refresh.
            is ApiResult.Failure -> if (me.error is ApiError.Unauthorized) return me else pending
        }
        store.save(stored)
        return ApiResult.Success(stored.toSession())
    }

    override suspend fun refreshProfile(): ApiResult<Unit> {
        val current = store.currentSession() ?: return ApiResult.Success(Unit)
        return when (val me = network.me()) {
            is ApiResult.Failure -> me
            is ApiResult.Success -> {
                store.updateIfToken(current.token) { it.withProfile(me.value) }
                ApiResult.Success(Unit)
            }
        }
    }

    override suspend fun logout() {
        val current = store.currentSession() ?: return
        network.logout()
        accountData.clear()
        store.clearIfToken(current.token)
    }
}

internal fun StoredSession.withProfile(me: Me) = copy(
    userName = me.userName,
    tenantName = me.tenantName,
    timeZone = me.timeZone.id,
    userPhone = me.userPhone,
    tenantMode = me.tenantMode.apiValue,
    role = me.role.apiValue,
    staffId = me.staffId,
    staff = me.staff.map { StoredStaff(it.id, it.displayName) },
)

internal fun StoredSession.toSession() = Session(
    userName = userName,
    tenantName = tenantName,
    timeZone = timeZone?.let { runCatching { ZoneId.of(it) }.getOrNull() } ?: Session.DEFAULT_TIME_ZONE,
    userPhone = userPhone,
    tenantUi = TenantUi(
        // Before the first GET /me answers: solo and no owner-only controls; the server checks permissions anyway.
        mode = TenantMode.fromApi(tenantMode),
        role = MembershipRole.fromApi(role),
        ownStaffId = staffId,
        staff = staff.map { StaffMember(it.id, it.displayName) },
    ),
    key = sessionKey(token),
)

/** Short SHA-256 of the token: stable for one sign-in, useless for authentication. */
private fun sessionKey(token: String): String =
    MessageDigest.getInstance("SHA-256").digest(token.encodeToByteArray())
        .take(SESSION_KEY_BYTES)
        .joinToString("") { "%02x".format(it) }

private const val SESSION_KEY_BYTES = 8
