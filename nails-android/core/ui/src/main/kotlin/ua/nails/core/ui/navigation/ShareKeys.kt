package ua.nails.core.ui.navigation

import androidx.navigation3.runtime.NavKey
import kotlinx.serialization.Serializable

/**
 * «Поділитись» (architecture 10.10, plan 1.4.10): the bottom sheet with the booking link, the QR code and the
 * master's messengers. «Сьогодні» (`:feature:schedule`) opens it; `:feature:settings` shows it.
 */
@Serializable
data object ShareKey : NavKey
