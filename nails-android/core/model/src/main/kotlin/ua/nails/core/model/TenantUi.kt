package ua.nails.core.model

/**
 * What the interface shows for solo and studio (architecture 10.8), derived from GET /me.
 *
 * Studio controls (master chips, the "master" field, price overrides, per-master statistics, "Майстри" in
 * settings) are only for the **studio owner**. A master in a studio sees the same interface as a solo master:
 * the server returns only their own schedule and clients and checks every permission.
 */
data class TenantUi(
    val mode: TenantMode = TenantMode.Solo,
    val role: MembershipRole = MembershipRole.Owner,
    /** `staff` record of the signed-in user in this tenant. */
    val ownStaffId: String? = null,
    /** Masters whose schedule the user sees: all active ones for the owner, only their own for a master. */
    val staff: List<StaffMember> = emptyList(),
) {
    val showsStudioControls: Boolean get() = mode == TenantMode.Studio && role == MembershipRole.Owner

    val isOwner: Boolean get() = role == MembershipRole.Owner

    fun staffName(staffId: String): String? = staff.firstOrNull { it.id == staffId }?.displayName?.takeIf { it.isNotBlank() }

    companion object {
        /** Before GET /me answered: the simplest interface, nothing studio-specific. */
        val Solo = TenantUi()
    }
}
