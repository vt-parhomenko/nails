package ua.nails.core.network.model

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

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

/** GET /services item (ServiceResource, architecture 7.16): only what the appointment form reads. */
@Serializable
internal data class ServiceDto(
    val id: String,
    val kind: String? = null,
    val name: String? = null,
    @SerialName("duration_min") val durationMin: Int = 0,
    @SerialName("price_amount") val priceAmount: Long = 0,
    @SerialName("price_is_from") val priceIsFrom: Boolean = false,
    val currency: String? = null,
    @SerialName("is_active") val isActive: Boolean = true,
    val position: Int = 0,
    @SerialName("addon_ids") val addonIds: List<String> = emptyList(),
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
