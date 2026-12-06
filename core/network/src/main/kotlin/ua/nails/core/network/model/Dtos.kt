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
    val client: ClientDto? = null,
    @SerialName("client_name_snapshot") val clientNameSnapshot: String? = null,
    val items: List<AppointmentItemDto> = emptyList(),
    @SerialName("total_price_amount") val totalPriceAmount: Long? = null,
    val currency: String? = null,
    @SerialName("client_comment") val clientComment: String? = null,
    @SerialName("staff_note") val staffNote: String? = null,
)

@Serializable
internal data class ClientDto(
    val id: String? = null,
    @SerialName("display_name") val displayName: String? = null,
    val phone: String? = null,
)

@Serializable
internal data class AppointmentItemDto(
    val name: String? = null,
    val kind: String? = null,
    @SerialName("duration_min") val durationMin: Int? = null,
    @SerialName("price_amount") val priceAmount: Long? = null,
)
