package ua.nails.feature.schedule

import androidx.annotation.StringRes
import ua.nails.core.model.OnlineBooking

// How a tile looks (TileLook, colors, reasons) is shared with the widget's strip of the day: `:core:ui` grid/TileLooks.kt.

/** Why clients cannot book this master online at all; null — they can. */
@StringRes
fun OnlineBooking.offLabel(): Int? = when (this) {
    OnlineBooking.Enabled -> null
    OnlineBooking.BookingPageUnavailable -> R.string.grid_booking_off_page
    OnlineBooking.StaffDisabled -> R.string.grid_booking_off_staff
    OnlineBooking.ServiceNotOnline -> R.string.grid_booking_off_service
    OnlineBooking.Unknown -> R.string.grid_booking_off_unknown
}
