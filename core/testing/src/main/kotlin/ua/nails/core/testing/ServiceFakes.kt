package ua.nails.core.testing

import java.time.LocalDate
import kotlinx.coroutines.CompletableDeferred
import ua.nails.core.data.BookingRulesRepository
import ua.nails.core.data.ScheduleRepository
import ua.nails.core.data.ServicesRepository
import ua.nails.core.model.BookingRules
import ua.nails.core.model.BookingRulesPeriod
import ua.nails.core.model.CatalogCategory
import ua.nails.core.model.ConfirmationMode
import ua.nails.core.model.DayMinute
import ua.nails.core.model.Money
import ua.nails.core.model.NewService
import ua.nails.core.model.Patch
import ua.nails.core.model.RuleOverrides
import ua.nails.core.model.ScheduleException
import ua.nails.core.model.ScheduleExceptionDraft
import ua.nails.core.model.ScheduleInterval
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceChanges
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.StaffServiceSetting
import ua.nails.core.model.WeeklyTemplate
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult

/**
 * Services "on the server" in memory: every call is recorded in [calls] (`"create"`, `"update s1"`, `"addons s1"`…);
 * [failOn] fails the first call whose record starts with the key, once; [loadFailure] fails reads.
 */
class FakeServicesRepository(services: List<Service> = emptyList()) : ServicesRepository {
    var services: List<Service> = services
    var catalog: List<CatalogCategory> = emptyList()
    val staffSettings = mutableMapOf<String, List<StaffServiceSetting>>()
    var loadFailure: ApiError? = null
    val failOn = mutableMapOf<String, ApiError>()
    val calls = mutableListOf<String>()
    val created = mutableListOf<NewService>()
    val updates = mutableListOf<Triple<String, Long, ServiceChanges>>()
    val staffPuts = mutableListOf<Pair<String, List<StaffServiceSetting>>>()

    /** Holds the next change until completed. */
    var pending: CompletableDeferred<Unit>? = null
    private var nextId = 1

    /** Number of GET /services calls. */
    val listCalls: Int get() = calls.count { it == "services" }

    override suspend fun services(): ApiResult<List<Service>> {
        calls += "services"
        return loadFailure?.let { ApiResult.Failure(it) } ?: ApiResult.Success(services.sortedWith(compareBy({ it.position }, { it.name })))
    }

    override suspend fun service(id: String): ApiResult<Service> {
        calls += "service $id"
        loadFailure?.let { return ApiResult.Failure(it) }
        return find(id)
    }

    override suspend fun catalog(): ApiResult<List<CatalogCategory>> {
        calls += "catalog"
        return loadFailure?.let { ApiResult.Failure(it) } ?: ApiResult.Success(catalog)
    }

    override suspend fun create(service: NewService): ApiResult<Service> {
        change("create")?.let { return it }
        created += service
        val added = Service(
            id = "new${nextId++}",
            kind = service.kind,
            name = service.name,
            durationMin = service.durationMin,
            price = Money(service.priceMinor, "UAH"),
            priceIsFrom = service.priceIsFrom,
            isActive = service.isActive,
            position = (services.maxOfOrNull { it.position } ?: 0) + 1,
            addonIds = service.addonIds,
            description = service.description,
            catalogServiceId = service.catalogServiceId,
            catalogCategoryId = service.catalogCategoryId,
            bufferAfterMin = service.bufferAfterMin,
            isBookableOnline = service.isBookableOnline,
            comboItemIds = service.comboItemIds,
            aliases = service.aliases,
            version = 1,
        )
        services = services + added
        return ApiResult.Success(added)
    }

    override suspend fun update(id: String, version: Long, changes: ServiceChanges): ApiResult<Service> {
        change("update $id")?.let { return it }
        updates += Triple(id, version, changes)
        return replace(id) { s ->
            s.copy(
                name = changes.name ?: s.name,
                description = changes.description.or(s.description),
                catalogServiceId = changes.catalogServiceId.or(s.catalogServiceId),
                catalogCategoryId = changes.catalogCategoryId.or(s.catalogCategoryId),
                durationMin = changes.durationMin ?: s.durationMin,
                price = changes.priceMinor?.let { Money(it, "UAH") } ?: s.price,
                priceIsFrom = changes.priceIsFrom ?: s.priceIsFrom,
                bufferAfterMin = changes.bufferAfterMin.or(s.bufferAfterMin),
                isBookableOnline = changes.isBookableOnline ?: s.isBookableOnline,
                isActive = changes.isActive ?: s.isActive,
                position = changes.position ?: s.position,
            )
        }
    }

    override suspend fun delete(id: String): ApiResult<Unit> {
        change("delete $id")?.let { return it }
        services = services.filterNot { it.id == id }
        return ApiResult.Success(Unit)
    }

    override suspend fun setComboItems(id: String, itemIds: List<String>): ApiResult<Service> {
        change("combo $id")?.let { return it }
        return replace(id) { it.copy(comboItemIds = itemIds) }
    }

    override suspend fun setAddons(id: String, addonIds: List<String>): ApiResult<Service> {
        change("addons $id")?.let { return it }
        return replace(id) { it.copy(addonIds = addonIds) }
    }

    override suspend fun setAliases(id: String, aliases: List<String>): ApiResult<Service> {
        change("aliases $id")?.let { return it }
        return replace(id) { it.copy(aliases = aliases) }
    }

    override suspend fun staffServices(staffId: String): ApiResult<List<StaffServiceSetting>> {
        calls += "staff $staffId"
        loadFailure?.let { return ApiResult.Failure(it) }
        val overrides = staffSettings[staffId].orEmpty().associateBy { it.serviceId }
        return ApiResult.Success(services.map { overrides[it.id] ?: StaffServiceSetting(it.id) })
    }

    override suspend fun setStaffServices(staffId: String, settings: List<StaffServiceSetting>): ApiResult<List<StaffServiceSetting>> {
        change("staff-put $staffId")?.let { return it }
        staffPuts += staffId to settings
        staffSettings[staffId] = settings.filterNot { it.isDefault }
        return staffServices(staffId)
    }

    private suspend fun change(call: String): ApiResult.Failure? {
        calls += call
        pending?.let {
            pending = null
            it.await()
        }
        val key = failOn.keys.firstOrNull { call.startsWith(it) } ?: return null
        return ApiResult.Failure(failOn.remove(key)!!)
    }

    private fun find(id: String): ApiResult<Service> =
        services.firstOrNull { it.id == id }?.let { ApiResult.Success(it) } ?: ApiResult.Failure(ApiError.Http(404, null))

    private fun replace(id: String, update: (Service) -> Service): ApiResult<Service> {
        val current = services.firstOrNull { it.id == id } ?: return ApiResult.Failure(ApiError.Http(404, null))
        val next = update(current).copy(version = current.version + 1)
        services = services.map { if (it.id == id) next else it }
        return ApiResult.Success(next)
    }
}

private fun <T> Patch<T>?.or(current: T): T = if (this != null) value else current

/** A schedule "on the server" in memory, per master; [failOn] works like in [FakeServicesRepository]. */
class FakeScheduleRepository : ScheduleRepository {
    val templates = mutableMapOf<String, List<WeeklyTemplate>>()
    val exceptions = mutableMapOf<String, List<ScheduleException>>()
    var loadFailure: ApiError? = null
    val failOn = mutableMapOf<String, ApiError>()
    val calls = mutableListOf<String>()
    val templatePuts = mutableListOf<Triple<String, LocalDate?, List<ScheduleInterval>>>()
    val exceptionWrites = mutableListOf<Pair<String, ScheduleExceptionDraft>>()
    private var nextId = 1

    override suspend fun templates(staffId: String): ApiResult<List<WeeklyTemplate>> {
        calls += "templates $staffId"
        return loadFailure?.let { ApiResult.Failure(it) } ?: ApiResult.Success(templates[staffId].orEmpty())
    }

    override suspend fun setTemplate(staffId: String, validFrom: LocalDate?, intervals: List<ScheduleInterval>): ApiResult<List<WeeklyTemplate>> {
        change("template $staffId")?.let { return it }
        templatePuts += Triple(staffId, validFrom, intervals)
        val from = validFrom ?: TEMPLATE_DEFAULT_FROM
        val kept = templates[staffId].orEmpty().filter { it.validFrom.isBefore(from) }
            .map { if (it.validTo == null || !it.validTo!!.isBefore(from)) it.copy(validTo = from.minusDays(1)) else it }
        val next = kept + WeeklyTemplate("t${nextId++}", from, null, intervals)
        templates[staffId] = next
        return ApiResult.Success(next)
    }

    override suspend fun exceptions(staffId: String, from: LocalDate, to: LocalDate): ApiResult<List<ScheduleException>> {
        calls += "exceptions $staffId $from $to"
        loadFailure?.let { return ApiResult.Failure(it) }
        return ApiResult.Success(exceptions[staffId].orEmpty().filter { !it.dateTo.isBefore(from) && !it.dateFrom.isAfter(to) })
    }

    override suspend fun createException(staffId: String, exception: ScheduleExceptionDraft): ApiResult<ScheduleException> {
        change("create-exception $staffId")?.let { return it }
        exceptionWrites += "create" to exception
        val created = exception.toException("e${nextId++}", staffId, 1)
        exceptions[staffId] = exceptions[staffId].orEmpty() + created
        return ApiResult.Success(created)
    }

    override suspend fun updateException(
        staffId: String,
        previous: ScheduleException,
        exception: ScheduleExceptionDraft,
    ): ApiResult<ScheduleException> {
        change("update-exception ${previous.id}")?.let { return it }
        exceptionWrites += previous.id to exception
        val current = exceptions[staffId].orEmpty().firstOrNull { it.id == previous.id } ?: return ApiResult.Failure(ApiError.Http(404, null))
        if (current.version != previous.version) return ApiResult.Failure(ApiError.Http(412, null))
        val next = exception.toException(previous.id, staffId, current.version + 1)
        exceptions[staffId] = exceptions[staffId].orEmpty().map { if (it.id == previous.id) next else it }
        return ApiResult.Success(next)
    }

    override suspend fun deleteException(staffId: String, exception: ScheduleException): ApiResult<Unit> {
        change("delete-exception ${exception.id}")?.let { return it }
        exceptions[staffId] = exceptions[staffId].orEmpty().filterNot { it.id == exception.id }
        return ApiResult.Success(Unit)
    }

    private fun ScheduleExceptionDraft.toException(id: String, staffId: String, version: Long) =
        ScheduleException(id, staffId, dateFrom, dateTo, mode, note, intervals, "manual", null, version)

    private fun change(call: String): ApiResult.Failure? {
        calls += call
        val key = failOn.keys.firstOrNull { call.startsWith(it) } ?: return null
        return ApiResult.Failure(failOn.remove(key)!!)
    }

    companion object {
        /** `valid_from` the fake uses when the app sends none ("today" of the tests). */
        val TEMPLATE_DEFAULT_FROM: LocalDate = LocalDate.of(2026, 12, 7)
    }
}

/** Booking rules "on the server" in memory; [failOn] works like in [FakeServicesRepository]. */
class FakeBookingRulesRepository(var rules: BookingRules = DEFAULT_RULES) : BookingRulesRepository {
    var periods: List<BookingRulesPeriod> = emptyList()
    var loadFailure: ApiError? = null
    val failOn = mutableMapOf<String, ApiError>()
    val calls = mutableListOf<String>()
    val ruleWrites = mutableListOf<BookingRules>()
    val periodWrites = mutableListOf<BookingRulesPeriod>()
    private var nextId = 1

    override suspend fun rules(): ApiResult<BookingRules> {
        calls += "rules"
        return loadFailure?.let { ApiResult.Failure(it) } ?: ApiResult.Success(rules)
    }

    override suspend fun update(rules: BookingRules): ApiResult<BookingRules> {
        change("update")?.let { return it }
        ruleWrites += rules
        this.rules = rules.copy(version = this.rules.version + 1)
        return ApiResult.Success(this.rules)
    }

    override suspend fun periods(): ApiResult<List<BookingRulesPeriod>> {
        calls += "periods"
        return loadFailure?.let { ApiResult.Failure(it) } ?: ApiResult.Success(periods)
    }

    override suspend fun createPeriod(dateFrom: LocalDate, dateTo: LocalDate?, rules: RuleOverrides): ApiResult<BookingRulesPeriod> {
        change("create-period")?.let { return it }
        val created = BookingRulesPeriod("p${nextId++}", dateFrom, dateTo, rules, 1)
        periodWrites += created
        periods = periods + created
        return ApiResult.Success(created)
    }

    override suspend fun updatePeriod(
        id: String,
        version: Long,
        dateFrom: LocalDate,
        dateTo: LocalDate?,
        rules: RuleOverrides,
    ): ApiResult<BookingRulesPeriod> {
        change("update-period $id")?.let { return it }
        val current = periods.firstOrNull { it.id == id } ?: return ApiResult.Failure(ApiError.Http(404, null))
        if (current.version != version) return ApiResult.Failure(ApiError.Http(412, null))
        val next = BookingRulesPeriod(id, dateFrom, dateTo, rules, version + 1)
        periodWrites += next
        periods = periods.map { if (it.id == id) next else it }
        return ApiResult.Success(next)
    }

    override suspend fun deletePeriod(id: String): ApiResult<Unit> {
        change("delete-period $id")?.let { return it }
        periods = periods.filterNot { it.id == id }
        return ApiResult.Success(Unit)
    }

    private fun change(call: String): ApiResult.Failure? {
        calls += call
        val key = failOn.keys.firstOrNull { call.startsWith(it) } ?: return null
        return ApiResult.Failure(failOn.remove(key)!!)
    }

    companion object {
        /** The rules a new tenant gets (architecture 4.4): auto confirmation, back to back, no compaction. */
        val DEFAULT_RULES = BookingRules(
            minLeadMinutes = 60,
            horizonDays = 60,
            slotStepMinutes = null,
            bufferBeforeMin = 0,
            bufferAfterMin = 0,
            compactionEnabled = false,
            compactionSlots = 3,
            confirmationMode = ConfirmationMode.Auto,
            allowAnyStaff = false,
            remindersEnabled = true,
            reminderTime = DayMinute.of(18),
            version = 1,
        )
    }
}
