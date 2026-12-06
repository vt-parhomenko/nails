package ua.nails.core.model

import java.time.ZoneId

/** Signed-in master. The token itself never leaves the data layer. */
data class Session(
    val userName: String?,
    val tenantName: String?,
    val timeZone: ZoneId,
) {
    companion object {
        /** Default tenant time zone (architecture 4.0) until GET /me says otherwise. */
        val DEFAULT_TIME_ZONE: ZoneId = ZoneId.of("Europe/Kyiv")
    }
}

/** Result of GET /me (architecture 7.4 and 10.8). */
data class Me(
    val userId: String,
    val userName: String?,
    val tenantId: String,
    val tenantName: String?,
    val tenantMode: TenantMode,
    val timeZone: ZoneId,
    val role: MembershipRole,
    val staff: List<StaffMember>,
)

enum class TenantMode { Solo, Studio }

enum class MembershipRole { Owner, Master }

data class StaffMember(val id: String, val displayName: String)
