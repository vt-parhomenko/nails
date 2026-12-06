package ua.nails.core.model

/**
 * A master of the tenant as «Майстри» shows it (GET /staff, architecture 7.21, 10.8): the owner sees every master,
 * inactive ones too, and manages them; a studio master sees only themselves. [color] — `#rrggbb` for the calendar or
 * null; [position] — the order in lists and in assigning «any master»; [version] goes to `If-Match` of PATCH.
 */
data class StaffDetails(
    val id: String,
    val displayName: String,
    val bio: String?,
    val color: String?,
    val position: Int,
    /** Takes online bookings from clients (the master can still book them). */
    val isBookable: Boolean,
    /** Works in the studio: an inactive master takes no bookings and cannot sign in. */
    val isActive: Boolean,
    /** Has an account to sign in to the app (masters are added by the operator for now). */
    val hasAccount: Boolean,
    val version: Long,
) {
    companion object {
        const val NAME_MAX = 100
        const val BIO_MAX = 1000
        const val POSITION_MAX = 100_000

        private val COLOR = Regex("^#[0-9a-fA-F]{6}$")

        /** The server's format of a master's color: `#rrggbb`. */
        fun isColor(value: String): Boolean = COLOR.matches(value)
    }
}

/**
 * PATCH /staff/{id}: only the given fields change; a [Patch] of null clears [bio] or [color]. Yourself and the last
 * active master can't be switched off (422 `errors.is_active`).
 */
data class StaffChanges(
    val displayName: String? = null,
    val bio: Patch<String?>? = null,
    val color: Patch<String?>? = null,
    val position: Int? = null,
    val isBookable: Boolean? = null,
    val isActive: Boolean? = null,
) {
    val isEmpty: Boolean
        get() = displayName == null && bio == null && color == null && position == null && isBookable == null && isActive == null
}
