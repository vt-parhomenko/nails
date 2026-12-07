package ua.nails.core.ui.appointment

import androidx.annotation.StringRes
import ua.nails.core.model.AppointmentSource
import ua.nails.core.ui.R

// Where an appointment came from, as the details of an appointment and the statistics of sources show it.

@StringRes
fun AppointmentSource.labelRes(): Int = when (this) {
    AppointmentSource.Web -> R.string.source_web
    AppointmentSource.TelegramMiniApp -> R.string.source_telegram_mini_app
    AppointmentSource.TelegramChat -> R.string.source_telegram_chat
    AppointmentSource.Viber -> R.string.source_viber
    AppointmentSource.Instagram -> R.string.source_instagram
    AppointmentSource.StaffApp -> R.string.source_staff_app
    AppointmentSource.StaffVoice -> R.string.source_staff_voice
    AppointmentSource.WebAdmin -> R.string.source_web_admin
    AppointmentSource.Unknown -> R.string.source_unknown
}

/** `src` of the link the client came from (architecture 10.10): `qr`, `link`, `ig`, `tg`; null for anything else. */
@StringRes
fun referralLabelRes(src: String): Int? = when (src) {
    "qr" -> R.string.referral_qr
    "link" -> R.string.referral_link
    "ig" -> R.string.referral_ig
    "tg" -> R.string.referral_tg
    else -> null
}
