package ua.nails.core.model

import java.time.ZoneId

/** Signed-in master. The token itself never leaves the data layer. */
data class Session(
    val userName: String?,
    val tenantName: String?,
    val timeZone: ZoneId,
    val userPhone: String? = null,
    val tenantUi: TenantUi = TenantUi.Solo,
    /**
     * Changes with every sign-in (new token, another tenant later): screen state of one sign-in is never
     * shown in another. Derived from the token, but reveals nothing about it.
     */
    val key: String = "",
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
    val userPhone: String? = null,
    val staffId: String? = null,
)

enum class TenantMode(val apiValue: String) {
    Solo("solo"),
    Studio("studio"),
    ;

    companion object {
        /** Unknown values fall back to solo: the simplest interface, the server checks permissions anyway. */
        fun fromApi(value: String?): TenantMode = if (value == Studio.apiValue) Studio else Solo
    }
}

enum class MembershipRole(val apiValue: String) {
    Owner("owner"),
    Master("master"),
    ;

    companion object {
        /** Unknown values fall back to master: fewer controls, never more than the server allows. */
        fun fromApi(value: String?): MembershipRole = if (value == Owner.apiValue) Owner else Master
    }
}

data class StaffMember(val id: String, val displayName: String)
