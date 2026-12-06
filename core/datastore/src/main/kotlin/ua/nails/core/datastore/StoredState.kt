package ua.nails.core.datastore

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/** Everything the app keeps about the signed-in master. Stored encrypted (architecture 10.9). */
@Serializable
data class StoredSession(
    val token: String,
    @SerialName("expires_at") val expiresAt: String? = null,
    @SerialName("user_name") val userName: String? = null,
    @SerialName("tenant_name") val tenantName: String? = null,
    @SerialName("time_zone") val timeZone: String? = null,
)

@Serializable
internal data class StoredState(
    /** Random per-install id sent as `device_id`; survives logout, not app reinstall. */
    @SerialName("device_id") val deviceId: String? = null,
    val session: StoredSession? = null,
)
