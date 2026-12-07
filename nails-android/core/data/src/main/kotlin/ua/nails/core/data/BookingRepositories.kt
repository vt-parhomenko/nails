package ua.nails.core.data

import java.time.LocalDate
import javax.inject.Inject
import ua.nails.core.model.CatalogCategory
import ua.nails.core.model.NewService
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceChanges
import ua.nails.core.model.StaffAvailability
import ua.nails.core.model.StaffServiceSetting
import ua.nails.core.network.ApiResult
import ua.nails.core.network.MasterNetworkDataSource

/**
 * Services of the tenant online (architecture 7.16): the list for the appointment form and the «Послуги» screens,
 * the standard catalog, changes (owner only; 403 for a studio master) and per-master settings. Every change bumps
 * `calendar_version` on the server, so the booking page shows new windows at once (6.8); nothing is cached here.
 */
interface ServicesRepository {
    /** Every service, inactive ones and add-ons included, by position. */
    suspend fun services(): ApiResult<List<Service>>

    suspend fun service(id: String): ApiResult<Service>

    /** The standard catalog (active categories with active items). */
    suspend fun catalog(): ApiResult<List<CatalogCategory>>

    suspend fun create(service: NewService): ApiResult<Service>

    /** Only the given fields; [version] goes to `If-Match` (412 when changed meanwhile). */
    suspend fun update(id: String, version: Long, changes: ServiceChanges): ApiResult<Service>

    /** 409 `service_in_use` when it is a part of a live combo. */
    suspend fun delete(id: String): ApiResult<Unit>

    suspend fun setComboItems(id: String, itemIds: List<String>): ApiResult<Service>

    suspend fun setAddons(id: String, addonIds: List<String>): ApiResult<Service>

    suspend fun setAliases(id: String, aliases: List<String>): ApiResult<Service>

    /** How a master does every live service. */
    suspend fun staffServices(staffId: String): ApiResult<List<StaffServiceSetting>>

    /** A master's settings whole (owner only). */
    suspend fun setStaffServices(staffId: String, settings: List<StaffServiceSetting>): ApiResult<List<StaffServiceSetting>>
}

/** Free windows for the master online (GET /availability, audience STAFF, architecture 6.8). */
interface AvailabilityRepository {
    /**
     * [staff] — a `staff_id`, [MasterNetworkDataSource.STAFF_ANY] or null for the user themselves; [excludeAppointmentId]
     * — the appointment being rescheduled, whose own time is then free.
     */
    suspend fun staffSlots(
        serviceId: String,
        addonIds: List<String>,
        staff: String?,
        from: LocalDate,
        to: LocalDate,
        excludeAppointmentId: String? = null,
    ): ApiResult<StaffAvailability>
}

internal class OnlineServicesRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
) : ServicesRepository {
    override suspend fun services(): ApiResult<List<Service>> = network.services()

    override suspend fun service(id: String): ApiResult<Service> = network.service(id)

    override suspend fun catalog(): ApiResult<List<CatalogCategory>> = network.catalog()

    override suspend fun create(service: NewService): ApiResult<Service> = network.createService(service)

    override suspend fun update(id: String, version: Long, changes: ServiceChanges): ApiResult<Service> =
        network.updateService(id, version, changes)

    override suspend fun delete(id: String): ApiResult<Unit> = network.deleteService(id)

    override suspend fun setComboItems(id: String, itemIds: List<String>): ApiResult<Service> = network.setComboItems(id, itemIds)

    override suspend fun setAddons(id: String, addonIds: List<String>): ApiResult<Service> = network.setServiceAddons(id, addonIds)

    override suspend fun setAliases(id: String, aliases: List<String>): ApiResult<Service> = network.setServiceAliases(id, aliases)

    override suspend fun staffServices(staffId: String): ApiResult<List<StaffServiceSetting>> = network.staffServices(staffId)

    override suspend fun setStaffServices(staffId: String, settings: List<StaffServiceSetting>): ApiResult<List<StaffServiceSetting>> =
        network.setStaffServices(staffId, settings)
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
        excludeAppointmentId: String?,
    ): ApiResult<StaffAvailability> = network.staffAvailability(serviceId, addonIds, staff, from, to, excludeAppointmentId)
}
