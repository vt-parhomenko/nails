package ua.nails.core.datastore

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/**
 * Everything the app keeps about the signed-in master. Stored encrypted (architecture 10.9). Profile fields come
 * from GET /me and are kept so that solo/studio controls (`TenantUi`) are right offline too. New fields must have
 * defaults: older files are read with them missing.
 */
@Serializable
data class StoredSession(
    val token: String,
    @SerialName("expires_at") val expiresAt: String? = null,
    @SerialName("user_name") val userName: String? = null,
    @SerialName("tenant_name") val tenantName: String? = null,
    @SerialName("time_zone") val timeZone: String? = null,
    @SerialName("user_phone") val userPhone: String? = null,
    /** API values: `solo` | `studio`. */
    @SerialName("tenant_mode") val tenantMode: String? = null,
    /** API values: `owner` | `master`. */
    val role: String? = null,
    @SerialName("staff_id") val staffId: String? = null,
    val staff: List<StoredStaff> = emptyList(),
)

@Serializable
data class StoredStaff(
    val id: String,
    @SerialName("display_name") val displayName: String,
)

@Serializable
internal data class StoredState(
    /** Random per-install id sent as `device_id`; survives logout, not app reinstall. */
    @SerialName("device_id") val deviceId: String? = null,
    val session: StoredSession? = null,
)
