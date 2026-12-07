package ua.nails.core.ui.grid

import androidx.annotation.StringRes
import androidx.compose.material3.ColorScheme
import androidx.compose.ui.graphics.Color
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.GridTile
import ua.nails.core.model.NotOfferedReason
import ua.nails.core.model.Phase
import ua.nails.core.model.SeatState
import ua.nails.core.ui.R

/**
 * How a tile of the day grid looks (plan 1.4.13, architecture 10.23) — in the day screen and in the home screen
 * widget's strip of the day alike, so both show the same states. Free tiles are outlined, like free seats; taken ones
 * are filled, the appointment in progress also with a bold outline.
 * Every look also has its own text and, for seats, an icon: the state never shows by color alone.
 */
enum class TileLook(@param:StringRes val legend: Int) {
    Open(R.string.grid_legend_open),
    NotOpen(R.string.grid_legend_not_open),
    Free(R.string.grid_legend_free),
    Gap(R.string.grid_legend_gap),
    Booked(R.string.grid_legend_booked),
    Pending(R.string.grid_legend_booked),
    Current(R.string.grid_legend_booked),
    BookedPast(R.string.grid_legend_past),
    Past(R.string.grid_legend_past),
    Break(R.string.grid_legend_break),
    Off(R.string.grid_legend_off),
}

fun GridTile.look(): TileLook = when (this) {
    is GridTile.Seat -> when (state) {
        SeatState.Open -> TileLook.Open
        SeatState.NotOpen -> TileLook.NotOpen
        SeatState.Past -> TileLook.Past
        SeatState.Unknown -> TileLook.Free
    }
    is GridTile.Gap -> if (past) TileLook.Past else TileLook.Gap
    is GridTile.Booked -> when {
        phase == Phase.Past || appointment.status.isInactive -> TileLook.BookedPast
        phase == Phase.Current -> TileLook.Current
        appointment.status == AppointmentStatus.Pending -> TileLook.Pending
        else -> TileLook.Booked
    }
    is GridTile.Break -> TileLook.Break
    is GridTile.Off -> TileLook.Off
}

/** The state of a tile in words, for TalkBack: a seat that is not open yet says why. */
@StringRes
fun GridTile.stateLabel(): Int = when (this) {
    is GridTile.Seat -> when (state) {
        SeatState.Open -> R.string.grid_legend_open
        SeatState.NotOpen -> reason.fullLabel()
        SeatState.Past -> R.string.grid_legend_past
        SeatState.Unknown -> R.string.grid_legend_free
    }
    is GridTile.Gap -> if (past) R.string.grid_legend_past else R.string.grid_legend_gap
    is GridTile.Booked -> R.string.grid_legend_booked
    is GridTile.Break -> R.string.grid_legend_break
    is GridTile.Off -> R.string.grid_legend_off
}

/**
 * Colors of a [TileLook]: only roles of the theme, every text role on its container at least WCAG AA in every
 * color scheme and mode (`TileLooksTest`). [border] null — a filled tile.
 */
data class TileColors(
    val container: Color,
    val content: Color,
    val supporting: Color,
    val border: Color?,
    val strongBorder: Boolean = false,
)

fun TileLook.colors(scheme: ColorScheme): TileColors = when (this) {
    TileLook.Open -> TileColors(scheme.surface, scheme.primary, scheme.primary, border = scheme.primary, strongBorder = true)
    TileLook.NotOpen -> TileColors(scheme.surface, scheme.onSurface, scheme.onSurfaceVariant, border = scheme.outline)
    TileLook.Free -> TileColors(scheme.surface, scheme.onSurface, scheme.onSurfaceVariant, border = scheme.outline)
    TileLook.Gap -> TileColors(scheme.surface, scheme.onSurfaceVariant, scheme.onSurfaceVariant, border = scheme.outline)
    TileLook.Booked -> TileColors(scheme.secondaryContainer, scheme.onSecondaryContainer, scheme.onSecondaryContainer, border = null)
    TileLook.Pending -> TileColors(scheme.tertiaryContainer, scheme.onTertiaryContainer, scheme.onTertiaryContainer, border = null)
    TileLook.Current -> TileColors(scheme.primaryContainer, scheme.onPrimaryContainer, scheme.onPrimaryContainer, border = scheme.primary, strongBorder = true)
    TileLook.BookedPast -> TileColors(scheme.surfaceContainerHigh, scheme.onSurfaceVariant, scheme.onSurfaceVariant, border = null)
    TileLook.Past -> TileColors(scheme.surfaceContainerLow, scheme.onSurfaceVariant, scheme.onSurfaceVariant, border = null)
    TileLook.Break -> TileColors(scheme.surfaceContainerHighest, scheme.onSurface, scheme.onSurfaceVariant, border = null)
    TileLook.Off -> TileColors(scheme.surfaceContainer, scheme.onSurfaceVariant, scheme.onSurfaceVariant, border = null)
}

/** Short reason on a seat, the full one in its tooltip and for TalkBack. */
@StringRes
fun NotOfferedReason?.shortLabel(): Int = when (this) {
    NotOfferedReason.Compaction -> R.string.reason_short_compaction
    NotOfferedReason.MinLead -> R.string.reason_short_min_lead
    NotOfferedReason.BeyondHorizon -> R.string.reason_short_beyond_horizon
    NotOfferedReason.OnlineBookingOff -> R.string.reason_short_online_off
    NotOfferedReason.Past -> R.string.grid_seat_past
    NotOfferedReason.Unknown, null -> R.string.reason_short_unknown
}

@StringRes
fun NotOfferedReason?.fullLabel(): Int = when (this) {
    NotOfferedReason.Compaction -> R.string.reason_compaction
    NotOfferedReason.MinLead -> R.string.reason_min_lead
    NotOfferedReason.BeyondHorizon -> R.string.reason_beyond_horizon
    NotOfferedReason.OnlineBookingOff -> R.string.reason_online_off
    NotOfferedReason.Past -> R.string.grid_seat_past
    NotOfferedReason.Unknown, null -> R.string.reason_unknown
}
