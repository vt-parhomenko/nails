package ua.nails.core.data

import java.time.LocalDate
import javax.inject.Inject
import ua.nails.core.model.Service
import ua.nails.core.model.StaffAvailability
import ua.nails.core.network.ApiResult
import ua.nails.core.network.MasterNetworkDataSource

/** Services of the tenant online (GET /services, architecture 7.16); the "Послуги" screens come in plan 1.4.4. */
interface ServicesRepository {
    /** Every service, inactive ones and add-ons included, by position. */
    suspend fun services(): ApiResult<List<Service>>
}

/** Free windows for the master online (GET /availability, audience STAFF, architecture 6.8). */
interface AvailabilityRepository {
    /** [staff] — a `staff_id`, [MasterNetworkDataSource.STAFF_ANY] or null for the user themselves. */
    suspend fun staffSlots(
        serviceId: String,
        addonIds: List<String>,
        staff: String?,
        from: LocalDate,
        to: LocalDate,
    ): ApiResult<StaffAvailability>
}

internal class OnlineServicesRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
) : ServicesRepository {
    override suspend fun services(): ApiResult<List<Service>> = network.services()
}

internal class OnlineAvailabilityRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
) : AvailabilityRepository {
    override suspend fun staffSlots(
        serviceId: String,
        addonIds: List<String>,
        staff: String?,
        from: LocalDate,
        to: LocalDate,
    ): ApiResult<StaffAvailability> = network.staffAvailability(serviceId, addonIds, staff, from, to)
}
