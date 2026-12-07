package ua.nails.core.testing

import ua.nails.core.data.StaffRepository
import ua.nails.core.model.StaffChanges
import ua.nails.core.model.StaffDetails
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult

/** Masters of a studio for tests: the owner Олена and the master Ірина (`position` 0 and 1). */
object TestStaff {
    fun owner() = StaffDetails(
        id = "s1",
        displayName = "Олена",
        bio = null,
        color = "#7b5bd6",
        position = 0,
        isBookable = true,
        isActive = true,
        hasAccount = true,
        version = 1,
    )

    fun master() = StaffDetails(
        id = "s2",
        displayName = "Ірина",
        bio = "Педикюр і дизайн",
        color = null,
        position = 1,
        isBookable = true,
        isActive = true,
        hasAccount = true,
        version = 3,
    )
}

/**
 * Masters in memory, kept in the server's order (`position`, then name). [failNext] fails the next call of any kind;
 * [nextUpdate] answers the next update instead of applying it (a 412 or 422 of the server).
 */
class FakeStaffRepository(staff: List<StaffDetails> = listOf(TestStaff.owner(), TestStaff.master())) : StaffRepository {
    var staff: List<StaffDetails> = staff
        private set
    var failNext: ApiError? = null
    var nextUpdate: ApiResult<StaffDetails>? = null
    val updates = mutableListOf<Triple<String, Long, StaffChanges>>()
    var loads = 0

    override suspend fun staff(): ApiResult<List<StaffDetails>> {
        loads++
        failNext?.let {
            failNext = null
            return ApiResult.Failure(it)
        }
        return ApiResult.Success(staff.sortedWith(compareBy<StaffDetails> { it.position }.thenBy { it.displayName }))
    }

    override suspend fun update(id: String, version: Long, changes: StaffChanges): ApiResult<StaffDetails> {
        updates += Triple(id, version, changes)
        failNext?.let {
            failNext = null
            return ApiResult.Failure(it)
        }
        nextUpdate?.let {
            nextUpdate = null
            return it
        }
        val current = staff.first { it.id == id }
        val next = current.copy(
            displayName = changes.displayName ?: current.displayName,
            bio = changes.bio?.let { it.value } ?: current.bio,
            color = changes.color?.let { it.value } ?: current.color,
            position = changes.position ?: current.position,
            isBookable = changes.isBookable ?: current.isBookable,
            isActive = changes.isActive ?: current.isActive,
            version = current.version + 1,
        )
        staff = staff.map { if (it.id == id) next else it }
        return ApiResult.Success(next)
    }
}
