package ua.nails.core.network.model

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject

// Wire format of master API v0 (architecture 7.1, 7.3, 7.4; contract notes in docs/api-contract-v0.md).

@Serializable
internal data class TokenRequestDto(
    val phone: String,
    val code: String,
    @SerialName("device_id") val deviceId: String,
    @SerialName("device_name") val deviceName: String,
    @SerialName("tenant_id") val tenantId: String? = null,
)

@Serializable
internal data class TokenDto(
    val token: String,
    @SerialName("expires_at") val expiresAt: String? = null,
)

@Serializable
internal data class MeDto(
    val user: UserDto,
    val tenant: TenantDto,
    val role: String? = null,
    @SerialName("staff_id") val staffId: String? = null,
    val staff: List<StaffDto> = emptyList(),
)

@Serializable
internal data class UserDto(
    val id: String,
    val name: String? = null,
    val phone: String? = null,
)

@Serializable
internal data class TenantDto(
    val id: String,
    val name: String? = null,
    val slug: String? = null,
    val mode: String? = null,
    val timezone: String? = null,
    val currency: String? = null,
)

@Serializable
internal data class StaffDto(
    val id: String,
    @SerialName("display_name") val displayName: String? = null,
)

/** Cursor page: `{"data": [...], "meta": {"next_cursor": "..."}}` (Laravel cursor pagination). */
@Serializable
internal data class PageDto<T>(
    val data: List<T>,
    val meta: PageMetaDto? = null,
)

@Serializable
internal data class PageMetaDto(
    @SerialName("next_cursor") val nextCursor: String? = null,
)

@Serializable
internal data class AppointmentDto(
    val id: String,
    val status: String? = null,
    @SerialName("starts_at") val startsAt: String,
    @SerialName("ends_at") val endsAt: String,
    @SerialName("staff_id") val staffId: String? = null,
    val source: String? = null,
    val client: ClientDto? = null,
    @SerialName("client_name_snapshot") val clientNameSnapshot: String? = null,
    val items: List<AppointmentItemDto> = emptyList(),
    @SerialName("total_duration_min") val totalDurationMin: Int? = null,
    @SerialName("total_price_amount") val totalPriceAmount: Long? = null,
    @SerialName("final_price_amount") val finalPriceAmount: Long? = null,
    val currency: String? = null,
    @SerialName("client_comment") val clientComment: String? = null,
    @SerialName("staff_note") val staffNote: String? = null,
    @SerialName("outside_hours") val outsideHours: Boolean = false,
    @SerialName("referral_src") val referralSrc: String? = null,
    @SerialName("confirmed_at") val confirmedAt: String? = null,
    @SerialName("cancelled_at") val cancelledAt: String? = null,
    @SerialName("cancelled_by") val cancelledBy: String? = null,
    @SerialName("cancel_reason") val cancelReason: String? = null,
    val version: Long? = null,
)

/**
 * A client inside an appointment (`id`, `display_name`, `phone`), and the whole card of GET/POST/PATCH /clients
 * (ClientResource, architecture 7.20).
 */
@Serializable
internal data class ClientDto(
    val id: String? = null,
    @SerialName("display_name") val displayName: String? = null,
    val phone: String? = null,
    val notes: String? = null,
    @SerialName("first_channel") val firstChannel: String? = null,
    @SerialName("created_by_staff_id") val createdByStaffId: String? = null,
    @SerialName("preferred_staff_id") val preferredStaffId: String? = null,
    @SerialName("is_blocked") val isBlocked: Boolean = false,
    @SerialName("blocked_at") val blockedAt: String? = null,
    @SerialName("blocked_reason") val blockedReason: String? = null,
    @SerialName("blocked_by") val blockedBy: String? = null,
    @SerialName("visits_count") val visitsCount: Int = 0,
    @SerialName("completed_visits_count") val completedVisitsCount: Int = 0,
    @SerialName("no_show_count") val noShowCount: Int = 0,
    @SerialName("last_visit_at") val lastVisitAt: String? = null,
    @SerialName("created_at") val createdAt: String? = null,
    val version: Long? = null,
)

// Bodies of the client endpoints (architecture 7.20). Nulls are not sent: a PATCH changes only the given fields,
// an empty string removes the phone or the notes.

@Serializable
internal data class CreateClientDto(
    @SerialName("display_name") val displayName: String,
    val phone: String? = null,
    val notes: String? = null,
)

@Serializable
internal data class UpdateClientDto(
    @SerialName("display_name") val displayName: String? = null,
    val phone: String? = null,
    val notes: String? = null,
)

@Serializable
internal data class BlockClientDto(
    val reason: String? = null,
)

@Serializable
internal data class MergeClientsDto(
    @SerialName("from_client_id") val fromClientId: String,
    @SerialName("into_client_id") val intoClientId: String,
)

/** POST /clients/merge and POST /client-merges/{id}/revert (ClientMergeResource): the merge with both cards. */
@Serializable
internal data class ClientMergeDto(
    val id: String,
    @SerialName("from_client_id") val fromClientId: String,
    @SerialName("into_client_id") val intoClientId: String,
    val reason: String? = null,
    @SerialName("created_at") val createdAt: String? = null,
    @SerialName("reverted_at") val revertedAt: String? = null,
    @SerialName("from_client") val fromClient: ClientDto,
    @SerialName("into_client") val intoClient: ClientDto,
)

@Serializable
internal data class AppointmentItemDto(
    @SerialName("service_id") val serviceId: String? = null,
    val name: String? = null,
    val kind: String? = null,
    @SerialName("duration_min") val durationMin: Int? = null,
    @SerialName("price_amount") val priceAmount: Long? = null,
)

// Bodies of the appointment endpoints (architecture 7.19). NetworkJson omits nulls and defaults, so an absent
// optional field is simply not sent.

@Serializable
internal data class CreateAppointmentDto(
    @SerialName("client_id") val clientId: String? = null,
    val client: NewClientDto? = null,
    @SerialName("service_id") val serviceId: String,
    @SerialName("addon_ids") val addonIds: List<String>? = null,
    @SerialName("staff_id") val staffId: String? = null,
    val start: String,
    @SerialName("outside_hours") val outsideHours: Boolean? = null,
    @SerialName("notify_client") val notifyClient: Boolean? = null,
    @SerialName("staff_note") val staffNote: String? = null,
)

@Serializable
internal data class NewClientDto(
    val name: String,
    val phone: String? = null,
)

/** PATCH /appointments/{id}: only the given fields change; an empty note removes it. */
@Serializable
internal data class UpdateAppointmentDto(
    @SerialName("staff_note") val staffNote: String? = null,
    @SerialName("final_price_amount") val finalPriceAmount: Long? = null,
)

@Serializable
internal data class DecisionDto(
    @SerialName("notify_client") val notifyClient: Boolean? = null,
)

@Serializable
internal data class CancelDto(
    val reason: String? = null,
    @SerialName("notify_client") val notifyClient: Boolean? = null,
)

@Serializable
internal data class CompleteDto(
    @SerialName("final_price_amount") val finalPriceAmount: Long? = null,
)

@Serializable
internal data class RescheduleDto(
    val start: String,
    @SerialName("staff_id") val staffId: String? = null,
    @SerialName("service_id") val serviceId: String? = null,
    @SerialName("addon_ids") val addonIds: List<String>? = null,
    @SerialName("outside_hours") val outsideHours: Boolean? = null,
    @SerialName("notify_client") val notifyClient: Boolean? = null,
)

/** GET/POST/PATCH /services (ServiceResource, architecture 7.16). */
@Serializable
internal data class ServiceDto(
    val id: String,
    val kind: String? = null,
    val name: String? = null,
    val description: String? = null,
    @SerialName("catalog_service_id") val catalogServiceId: String? = null,
    @SerialName("catalog_category_id") val catalogCategoryId: String? = null,
    @SerialName("duration_min") val durationMin: Int = 0,
    @SerialName("price_amount") val priceAmount: Long = 0,
    @SerialName("price_is_from") val priceIsFrom: Boolean = false,
    val currency: String? = null,
    @SerialName("buffer_before_min") val bufferBeforeMin: Int? = null,
    @SerialName("buffer_after_min") val bufferAfterMin: Int? = null,
    @SerialName("is_bookable_online") val isBookableOnline: Boolean = true,
    @SerialName("is_active") val isActive: Boolean = true,
    val position: Int = 0,
    @SerialName("combo_item_ids") val comboItemIds: List<String> = emptyList(),
    @SerialName("addon_ids") val addonIds: List<String> = emptyList(),
    val aliases: List<String> = emptyList(),
    val version: Long? = null,
)

/** POST /services. Nulls are not sent: no catalog item — the master's own service, no break — from the rules. */
@Serializable
internal data class CreateServiceDto(
    val kind: String,
    val name: String,
    @SerialName("catalog_service_id") val catalogServiceId: String? = null,
    @SerialName("catalog_category_id") val catalogCategoryId: String? = null,
    val description: String? = null,
    @SerialName("duration_min") val durationMin: Int,
    @SerialName("price_amount") val priceAmount: Long,
    @SerialName("price_is_from") val priceIsFrom: Boolean,
    @SerialName("buffer_after_min") val bufferAfterMin: Int? = null,
    @SerialName("is_bookable_online") val isBookableOnline: Boolean,
    @SerialName("is_active") val isActive: Boolean,
    @SerialName("combo_item_ids") val comboItemIds: List<String>? = null,
    @SerialName("addon_ids") val addonIds: List<String>? = null,
    val aliases: List<String>? = null,
)

/** PUT /services/{id}/combo-items: the parts, whole. */
@Serializable
internal data class ComboItemsDto(
    @SerialName("combo_item_ids") val comboItemIds: List<String>,
)

/** PUT /services/{id}/addons: the add-ons of a main service or a combo, whole; `[]` — none. */
@Serializable
internal data class AddonIdsDto(
    @SerialName("addon_ids") val addonIds: List<String>,
)

/** PUT /services/{id}/aliases: everyday names, whole. */
@Serializable
internal data class AliasesDto(
    val aliases: List<String>,
)

/** GET /catalog/services item: a category with its active items (CatalogCategoryResource, architecture 4.3.1). */
@Serializable
internal data class CatalogCategoryDto(
    val id: String,
    val code: String? = null,
    val name: String? = null,
    val services: List<CatalogServiceDto> = emptyList(),
)

@Serializable
internal data class CatalogServiceDto(
    val id: String,
    val code: String? = null,
    val name: String? = null,
    @SerialName("default_kind") val defaultKind: String? = null,
    val synonyms: List<String> = emptyList(),
)

/** GET/PUT /staff/{id}/services item: null price or duration — as in the service. */
@Serializable
internal data class StaffServiceDto(
    @SerialName("service_id") val serviceId: String,
    @SerialName("is_enabled") val isEnabled: Boolean = true,
    @SerialName("price_amount") val priceAmount: Long? = null,
    @SerialName("duration_min") val durationMin: Int? = null,
)

/** PUT /staff/{id}/services body: the master's settings whole; a service not named is the default. */
@Serializable
internal data class StaffServicesDto(
    val services: List<StaffServiceDto>,
)

/** A row of a weekly template or an exception (ScheduleIntervalResource): `HH:MM`, the end may be `24:00`. */
@Serializable
internal data class ScheduleIntervalDto(
    val weekday: Int? = null,
    val start: String,
    val end: String,
    val kind: String? = null,
)

/** GET/PUT /staff/{id}/schedule/templates item (WeeklyTemplateResource, architecture 7.17). */
@Serializable
internal data class WeeklyTemplateDto(
    val id: String,
    @SerialName("valid_from") val validFrom: String,
    @SerialName("valid_to") val validTo: String? = null,
    val intervals: List<ScheduleIntervalDto> = emptyList(),
)

/** PUT /staff/{id}/schedule/templates body: the template whole; no `valid_from` — from today. */
@Serializable
internal data class WeeklyTemplateBodyDto(
    @SerialName("valid_from") val validFrom: String? = null,
    val intervals: List<ScheduleIntervalDto>,
)

/** GET/POST/PATCH /staff/{id}/schedule/exceptions (ScheduleExceptionResource, architecture 7.17). */
@Serializable
internal data class ScheduleExceptionDto(
    val id: String,
    @SerialName("staff_id") val staffId: String? = null,
    @SerialName("date_from") val dateFrom: String,
    @SerialName("date_to") val dateTo: String? = null,
    val mode: String? = null,
    val note: String? = null,
    val source: String? = null,
    val intervals: List<ScheduleIntervalDto> = emptyList(),
    @SerialName("created_at") val createdAt: String? = null,
    val version: Long? = null,
)

/** GET/PUT /booking-rules (BookingRulesResource, architecture 7.18). */
@Serializable
internal data class BookingRulesDto(
    @SerialName("min_lead_minutes") val minLeadMinutes: Int = 0,
    @SerialName("horizon_days") val horizonDays: Int = 1,
    @SerialName("slot_step_minutes") val slotStepMinutes: Int? = null,
    @SerialName("default_buffer_before_min") val bufferBeforeMin: Int = 0,
    @SerialName("default_buffer_after_min") val bufferAfterMin: Int = 0,
    @SerialName("compaction_enabled") val compactionEnabled: Boolean = false,
    @SerialName("compaction_slots") val compactionSlots: Int = 1,
    @SerialName("confirmation_mode") val confirmationMode: String? = null,
    @SerialName("allow_any_staff") val allowAnyStaff: Boolean = false,
    @SerialName("reminders_enabled") val remindersEnabled: Boolean = false,
    @SerialName("reminder_time") val reminderTime: String? = null,
    val version: Long? = null,
)

/** GET/POST/PATCH /booking-rules/periods (BookingRulesPeriodResource): null — «як у загальних правилах». */
@Serializable
internal data class BookingRulesPeriodDto(
    val id: String,
    @SerialName("date_from") val dateFrom: String,
    @SerialName("date_to") val dateTo: String? = null,
    @SerialName("min_lead_minutes") val minLeadMinutes: Int? = null,
    @SerialName("horizon_days") val horizonDays: Int? = null,
    @SerialName("slot_step_minutes") val slotStepMinutes: Int? = null,
    @SerialName("default_buffer_before_min") val bufferBeforeMin: Int? = null,
    @SerialName("default_buffer_after_min") val bufferAfterMin: Int? = null,
    @SerialName("compaction_enabled") val compactionEnabled: Boolean? = null,
    @SerialName("compaction_slots") val compactionSlots: Int? = null,
    @SerialName("confirmation_mode") val confirmationMode: String? = null,
    @SerialName("allow_any_staff") val allowAnyStaff: Boolean? = null,
    val version: Long? = null,
)

/** Lists returned whole: `{"data": [...]}`. */
@Serializable
internal data class ListDto<T>(
    val data: List<T>,
)

/** GET /availability `data` (StaffAvailabilityResource, architecture 6.8). */
@Serializable
internal data class StaffAvailabilityDto(
    @SerialName("service_id") val serviceId: String,
    @SerialName("staff_id") val staffId: String? = null,
    val timezone: String? = null,
    val currency: String? = null,
    val staff: List<StaffOfferDto> = emptyList(),
    val days: List<AvailabilityDayDto> = emptyList(),
)

@Serializable
internal data class StaffOfferDto(
    @SerialName("staff_id") val staffId: String,
    @SerialName("duration_min") val durationMin: Int = 0,
    @SerialName("price_amount") val priceAmount: Long = 0,
)

@Serializable
internal data class AvailabilityDayDto(
    val date: String,
    val slots: List<SlotDto> = emptyList(),
)

@Serializable
internal data class SlotDto(
    val start: String,
    val end: String,
    val recommended: Boolean = false,
    @SerialName("staff_ids") val staffIds: List<String> = emptyList(),
)

/** An item of the `alternatives` extension of 409 `slot_taken`. */
@Serializable
internal data class SlotAlternativeDto(
    val start: String,
    val end: String,
    @SerialName("staff_id") val staffId: String? = null,
)

/** GET /calendar `data` (architecture 7.12): moments are ISO 8601 in the tenant time zone offset. */
@Serializable
internal data class CalendarDto(
    val from: String,
    val to: String,
    val timezone: String? = null,
    @SerialName("calendar_version") val calendarVersion: Long = 0,
    val days: List<CalendarDayDto> = emptyList(),
)

@Serializable
internal data class CalendarDayDto(
    val date: String,
    val staff: List<StaffDayDto> = emptyList(),
)

@Serializable
internal data class StaffDayDto(
    @SerialName("staff_id") val staffId: String,
    @SerialName("work_intervals") val workIntervals: List<TimeSpanDto> = emptyList(),
    val breaks: List<TimeSpanDto> = emptyList(),
    val appointments: List<CalendarAppointmentDto> = emptyList(),
)

@Serializable
internal data class TimeSpanDto(
    val start: String,
    val end: String,
)

@Serializable
internal data class CalendarAppointmentDto(
    val id: String,
    val status: String? = null,
    @SerialName("starts_at") val startsAt: String,
    @SerialName("ends_at") val endsAt: String,
    @SerialName("buffer_before_min") val bufferBeforeMin: Int = 0,
    @SerialName("buffer_after_min") val bufferAfterMin: Int = 0,
    @SerialName("client_name") val clientName: String? = null,
    @SerialName("service_names") val serviceNames: List<String> = emptyList(),
)

/** GET /calendar/slots `data` (CalendarSlotsResource, architecture 7.24). */
@Serializable
internal data class CalendarSlotsDto(
    val from: String,
    val to: String,
    val timezone: String? = null,
    @SerialName("calendar_version") val calendarVersion: Long = 0,
    @SerialName("as_of") val asOf: String,
    @SerialName("service_id") val serviceId: String? = null,
    @SerialName("addon_ids") val addonIds: List<String> = emptyList(),
    val staff: List<StaffSlotsDto> = emptyList(),
)

@Serializable
internal data class StaffSlotsDto(
    @SerialName("staff_id") val staffId: String,
    @SerialName("online_booking") val onlineBooking: String? = null,
    val service: SlotServiceDto? = null,
    val days: List<StaffSlotDayDto> = emptyList(),
)

@Serializable
internal data class SlotServiceDto(
    val id: String,
    val name: String = "",
    @SerialName("duration_min") val durationMin: Int = 0,
)

@Serializable
internal data class StaffSlotDayDto(
    val date: String,
    @SerialName("slot_step_min") val slotStepMin: Int? = null,
    val slots: List<FreeSlotDto> = emptyList(),
)

@Serializable
internal data class FreeSlotDto(
    val start: String,
    val end: String,
    val offered: Boolean = false,
    @SerialName("not_offered_reason") val notOfferedReason: String? = null,
)

/** GET /tenant/share (architecture 7.4, 7.15); unfilled contacts and the bot (until stage 2) are null. */
@Serializable
internal data class TenantShareDto(
    @SerialName("booking_url") val bookingUrl: String,
    @SerialName("qr_url") val qrUrl: String,
    @SerialName("instagram_bio_url") val instagramBioUrl: String,
    @SerialName("landing_url") val landingUrl: String,
    @SerialName("qr_caption") val qrCaption: String,
    val telegram: TelegramShareDto? = null,
    val instagram: InstagramShareDto? = null,
    val viber: ViberShareDto? = null,
)

@Serializable
internal data class TelegramShareDto(
    val url: String,
    val username: String,
    @SerialName("has_main_web_app") val hasMainWebApp: Boolean = false,
    val status: String = "active",
)

@Serializable
internal data class InstagramShareDto(val url: String, val username: String)

@Serializable
internal data class ViberShareDto(val url: String)

/**
 * POST /realtime/token `data` (architecture 7.7): a Mercure subscriber JWT for one SSE connection and the hub address
 * with the matchers the token allows. `topics` repeat what `subscribe_url` already carries and are not read.
 */
@Serializable
internal data class RealtimeTokenDto(
    val token: String,
    @SerialName("expires_at") val expiresAt: String? = null,
    @SerialName("subscribe_url") val subscribeUrl: String,
)

/** GET /staff item, PATCH /staff/{id} `data` (architecture 7.21): a master for «Майстри». */
@Serializable
internal data class StaffDetailsDto(
    val id: String,
    @SerialName("display_name") val displayName: String = "",
    val bio: String? = null,
    val color: String? = null,
    val position: Int = 0,
    @SerialName("is_bookable") val isBookable: Boolean = true,
    @SerialName("is_active") val isActive: Boolean = true,
    @SerialName("has_account") val hasAccount: Boolean = false,
    val version: Long,
)

/** GET/PATCH /tenant `data` (architecture 7.15). */
@Serializable
internal data class TenantProfileDto(
    val id: String,
    val slug: String,
    val name: String,
    val mode: String? = null,
    val city: String? = null,
    val address: String? = null,
    @SerialName("address_precision") val addressPrecision: String? = null,
    val lat: Double? = null,
    val lng: Double? = null,
    val contacts: TenantContactsDto = TenantContactsDto(),
    val version: Long,
)

@Serializable
internal data class TenantContactsDto(
    @SerialName("phone_public") val phonePublic: String? = null,
    @SerialName("instagram_username") val instagramUsername: String? = null,
    @SerialName("viber_url") val viberUrl: String? = null,
)

/** GET/PUT /tenant/landing `data` (architecture 7.23); `blocks` are read leniently (booleans by the resource). */
@Serializable
internal data class LandingDto(
    val url: String,
    @SerialName("accent_color") val accentColor: String,
    @SerialName("accent_presets") val accentPresets: List<AccentPresetDto> = emptyList(),
    val headline: String? = null,
    val about: String? = null,
    val hero: LandingPhotoDto? = null,
    val avatar: LandingPhotoDto? = null,
    val contacts: List<LandingContactDto> = emptyList(),
    val services: List<LandingServiceDto> = emptyList(),
    val blocks: JsonObject = JsonObject(emptyMap()),
    val indexable: Boolean = true,
    @SerialName("published_at") val publishedAt: String? = null,
    @SerialName("has_unpublished_changes") val hasUnpublishedChanges: Boolean = false,
    val version: Long = 0,
)

@Serializable
internal data class AccentPresetDto(val key: String, val color: String)

@Serializable
internal data class LandingPhotoDto(
    val status: String? = null,
    val width: Int? = null,
    val height: Int? = null,
    val url: String? = null,
    @SerialName("thumbnail_url") val thumbnailUrl: String? = null,
)

@Serializable
internal data class LandingContactDto(val kind: String, val visible: Boolean = true, val filled: Boolean = true)

@Serializable
internal data class LandingServiceDto(
    @SerialName("service_id") val serviceId: String,
    val name: String = "",
    val visible: Boolean = true,
)

/** An item of GET /portfolio and the answers of its changes (architecture 7.23). */
@Serializable
internal data class PortfolioItemDto(
    val id: String,
    val status: String? = null,
    val width: Int? = null,
    val height: Int? = null,
    val url: String? = null,
    @SerialName("thumbnail_url") val thumbnailUrl: String? = null,
    val caption: String? = null,
    @SerialName("staff_id") val staffId: String? = null,
    @SerialName("service_id") val serviceId: String? = null,
    val position: Int = 0,
    val version: Long = 0,
)

@Serializable
internal data class PortfolioOrderDto(val ids: List<String>)

/** GET /stats/summary `data` (architecture 7.22): money in kopiyky with the tenant currency. */
@Serializable
internal data class StatsSummaryDto(
    val from: String,
    val to: String,
    @SerialName("staff_id") val staffId: String? = null,
    val currency: String? = null,
    val appointments: StatsAppointmentsDto = StatsAppointmentsDto(),
    val cancellations: StatsCancellationsDto = StatsCancellationsDto(),
    @SerialName("revenue_amount") val revenueAmount: Long = 0,
    @SerialName("average_check_amount") val averageCheckAmount: Long? = null,
    @SerialName("top_services") val topServices: List<StatsTopServiceDto> = emptyList(),
    val sources: List<StatsSourceDto> = emptyList(),
    val clients: StatsClientsDto = StatsClientsDto(),
)

@Serializable
internal data class StatsAppointmentsDto(
    val total: Int = 0,
    val pending: Int = 0,
    val confirmed: Int = 0,
    val completed: Int = 0,
    val cancelled: Int = 0,
    val declined: Int = 0,
    @SerialName("no_show") val noShow: Int = 0,
)

@Serializable
internal data class StatsCancellationsDto(
    val total: Int = 0,
    @SerialName("by_client") val byClient: Int = 0,
    @SerialName("by_staff") val byStaff: Int = 0,
    @SerialName("by_other") val byOther: Int = 0,
)

@Serializable
internal data class StatsTopServiceDto(
    @SerialName("service_id") val serviceId: String,
    val name: String = "",
    val kind: String? = null,
    val visits: Int = 0,
)

@Serializable
internal data class StatsSourceDto(
    val source: String? = null,
    @SerialName("referral_src") val referralSrc: String? = null,
    val appointments: Int = 0,
)

@Serializable
internal data class StatsClientsDto(val total: Int = 0, val new: Int = 0, val returning: Int = 0)

/** GET /usage `data` (plan 1.5.1, architecture 8.11): percent only. */
@Serializable
internal data class UsageDto(
    @SerialName("remaining_percent") val remainingPercent: Int,
    val state: String? = null,
    @SerialName("period_ends_on") val periodEndsOn: String? = null,
    @SerialName("ai_daily_limit_reached") val aiDailyLimitReached: Boolean = false,
)
